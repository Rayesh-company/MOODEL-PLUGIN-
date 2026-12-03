<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\artifact_registry;
use local_rayeshcore\studio_access;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('id', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
$context = studio_access::require_course($courseid);
$url = new moodle_url('/local/rayeshcore/history.php', ['id' => $courseid]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('legacyhistory', 'local_rayeshcore'));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

$links = [];
foreach (artifact_registry::legacy_history($courseid) as $record) {
    $links[] = html_writer::link(
        new moodle_url('/mod/quiz/view.php', ['id' => $record->nativecmid]),
        format_string($record->title, true, ['context' => $context]),
    );
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('legacyhistory', 'local_rayeshcore'));
if ($links) {
    echo html_writer::alist($links);
} else {
    echo $OUTPUT->notification(get_string('legacyhistoryempty', 'local_rayeshcore'), \core\output\notification::NOTIFY_INFO);
}
echo $OUTPUT->footer();
