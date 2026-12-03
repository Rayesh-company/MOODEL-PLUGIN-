<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\form\register_source;
use local_rayeshcore\restore_links;
use local_rayeshcore\source_registry;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('id', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
$context = context_course::instance($courseid);
require_capability('local/rayeshcore:usestudio', $context);

$url = new moodle_url('/local/rayeshcore/studio.php', ['id' => $courseid]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('pluginname', 'local_rayeshcore'));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

$resources = source_registry::list_resources($courseid);
$options = [];
$selection = [];
foreach ($resources as $resource) {
    $key = $resource['cmid'] . ':' . $resource['fileid'];
    $selection[$key] = $resource;
    $options[$key] = get_string('sourceoption', 'local_rayeshcore', (object) [
        'name' => format_string($resource['name'], true, ['context' => $context]),
        'filename' => s($resource['filename']),
        'state' => get_string('source_' . $resource['state'], 'local_rayeshcore'),
    ]);
}

$form = $options ? new register_source($url, ['options' => $options, 'courseid' => $courseid]) : null;
if (data_submitted()) {
    require_sesskey();
    $data = $form?->get_data();
    $resource = $data ? ($selection[$data->source] ?? null) : null;
    if (!$resource) {
        throw new moodle_exception('sourceunavailable', 'local_rayeshcore');
    }
    $revision = source_registry::register($courseid, $resource['cmid'], $resource['fileid']);
    redirect($url, get_string('sourceregistered', 'local_rayeshcore', $revision->id), null, \core\output\notification::NOTIFY_SUCCESS);
}

echo $OUTPUT->header();
$overview = [html_writer::link(
    new moodle_url('/local/rayeshcore/history.php', ['id' => $courseid]),
    get_string('legacyhistory', 'local_rayeshcore'),
)];
if (restore_links::list_for_course($courseid)) {
    $overview[] = html_writer::link(new moodle_url('/local/rayeshcore/restored.php', ['id' => $courseid]),
        get_string('restoredlinks', 'local_rayeshcore'));
}
if (has_capability('local/rayeshcore:manageartifacts', $context)) {
    $overview[] = html_writer::link(
        new moodle_url('/local/rayeshcore/jobs.php', ['id' => $courseid]),
        get_string('processingjobs', 'local_rayeshcore'),
    );
    $overview[] = html_writer::link(
        new moodle_url('/local/rayeshcore/packages.php', ['id' => $courseid]),
        get_string('studiocreate', 'local_rayeshcore'),
    );
}
if (has_any_capability(['local/rayeshcore:manageartifacts', 'local/rayeshcore:approve', 'local/rayeshcore:release'], $context)) {
    $overview[] = html_writer::link(
        new moodle_url('/local/rayeshcore/library.php', ['id' => $courseid]),
        get_string('studiolibrary', 'local_rayeshcore'),
    );
}
if (has_capability('local/rayeshcore:release', $context)) {
    $overview[] = html_writer::link(new moodle_url('/local/rayeshcore/knowledge.php', ['id' => $courseid]),
        get_string('courseknowledge', 'local_rayeshcore'));
}
echo $OUTPUT->heading(get_string('studiooverview', 'local_rayeshcore'));
echo html_writer::alist($overview);
echo $OUTPUT->heading(get_string('sourcesheading', 'local_rayeshcore'));
if (has_capability('local/rayeshcore:withdrawsources', $context)) {
    echo html_writer::tag('p', html_writer::link(
        new moodle_url('/local/rayeshcore/sources.php', ['id' => $courseid]),
        get_string('sourcelifecycleheading', 'local_rayeshcore'),
    ));
}
if ($form) {
    $form->display();
} else {
    echo $OUTPUT->notification(get_string('nosources', 'local_rayeshcore'), \core\output\notification::NOTIFY_INFO);
}
echo $OUTPUT->footer();
