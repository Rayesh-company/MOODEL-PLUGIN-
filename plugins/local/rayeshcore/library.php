<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\source_registry;
use local_rayeshcore\studio_access;
use local_rayeshcore\artifact_registry;
use local_rayeshcore\transcript_editor;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('id', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
$context = studio_access::require_course($courseid);
if (!has_any_capability(['local/rayeshcore:approve', 'local/rayeshcore:release'], $context)) {
    require_capability('local/rayeshcore:manageartifacts', $context);
}

$url = new moodle_url('/local/rayeshcore/library.php', ['id' => $courseid]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('studiolibrary', 'local_rayeshcore'));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

$drafts = $DB->get_records_sql(
    "SELECT r.id, a.title, a.kind, r.sourcejson, r.revisionno
       FROM {local_rayeshcore_artifact_revs} r
       JOIN {local_rayeshcore_artifacts} a ON a.id = r.artifactid
       JOIN {local_rayeshcore_packages} p ON p.id = a.packageid
      WHERE p.courseid = :courseid AND a.kind IN (:quiz, :transcript) AND a.legacysessionid IS NULL AND r.provenance <> :erased
        AND r.revisionno = (SELECT MAX(n.revisionno) FROM {local_rayeshcore_artifact_revs} n WHERE n.artifactid = a.id)
   ORDER BY r.timecreated DESC, r.id DESC",
    ['courseid' => $courseid, 'quiz' => 'quiz', 'transcript' => 'transcript', 'erased' => artifact_registry::ERASED_PROVENANCE],
    0,
    100,
);

$items = [];
foreach ($drafts as $draft) {
    try {
        if ($draft->kind === 'transcript') {
            transcript_editor::read($courseid, (int) $draft->id);
        } else {
            foreach (json_decode($draft->sourcejson, true, flags: JSON_THROW_ON_ERROR) as $sourceid) {
                source_registry::resolve($courseid, $sourceid);
            }
        }
    } catch (moodle_exception) {
        continue;
    }
    $items[] = html_writer::link(
        new moodle_url($draft->kind === 'transcript' ? '/local/rayeshcore/transcript.php' : '/local/rayeshcore/review.php',
            ['id' => $courseid, 'revision' => $draft->id]),
        s(get_string('studiolibraryrevision', 'local_rayeshcore', (object) [
            'title' => $draft->title, 'revision' => $draft->revisionno,
        ])),
    );
}

echo $OUTPUT->header();
echo html_writer::tag('p', html_writer::link(
    new moodle_url('/local/rayeshcore/studio.php', ['id' => $courseid]),
    get_string('pluginname', 'local_rayeshcore'),
));
echo $OUTPUT->heading(get_string('studiolibrary', 'local_rayeshcore'));
if ($items) {
    echo html_writer::alist($items);
} else {
    echo $OUTPUT->notification(get_string('studiolibraryempty', 'local_rayeshcore'), \core\output\notification::NOTIFY_INFO);
}
echo $OUTPUT->footer();
