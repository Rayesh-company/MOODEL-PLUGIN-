<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\assessment_reports;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('id', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
$context = context_course::instance($courseid);
$reports = assessment_reports::links($course);
$title = get_string('assessmentreports', 'local_rayeshcore');
$PAGE->set_url(new moodle_url('/local/rayeshcore/reports.php', ['id' => $courseid]));
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title($title);
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
if ($reports['marks']) {
    echo html_writer::tag('p', html_writer::link($reports['marks'], get_string('grades')));
}
if ($reports['responses']) {
    echo $OUTPUT->heading(get_string('assessmentresponses', 'local_rayeshcore'), 3);
    $links = [];
    foreach ($reports['responses'] as $report) {
        $links[] = html_writer::link($report['url'], format_string($report['name'], true, ['context' => $context]));
    }
    echo html_writer::alist($links);
}
if (!$reports['marks'] && !$reports['responses']) {
    echo $OUTPUT->notification(get_string('assessmentreportsnone', 'local_rayeshcore'), \core\output\notification::NOTIFY_INFO);
}
echo $OUTPUT->footer();
