<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\artifact_registry;
use local_rayeshcore\form\create_package;
use local_rayeshcore\studio_access;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('id', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
$context = studio_access::require_course($courseid);
require_capability('local/rayeshcore:manageartifacts', $context);

$url = new moodle_url('/local/rayeshcore/packages.php', ['id' => $courseid]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('packageworkspace_title', 'local_rayeshcore'));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

$form = new create_package($url, ['courseid' => $courseid]);
if (data_submitted()) {
    require_sesskey();
    if ($data = $form->get_data()) {
        artifact_registry::create_package($courseid, $data->name, $data->objective ?? '');
        redirect($url, get_string('packageworkspace_created', 'local_rayeshcore'), null, \core\output\notification::NOTIFY_SUCCESS);
    }
}

$conditions = ['courseid' => $courseid];
$perpage = 25;
$total = $DB->count_records('local_rayeshcore_packages', $conditions);
$lastpage = intdiv(max(0, $total - 1), $perpage);
$page = min(max(0, optional_param('page', 0, PARAM_INT)), $lastpage);
$packages = $DB->get_records(
    'local_rayeshcore_packages',
    $conditions,
    'timecreated DESC, id DESC',
    'id, name, objective',
    $page * $perpage,
    $perpage,
);

echo $OUTPUT->header();
echo html_writer::tag('p', html_writer::link(
    new moodle_url('/local/rayeshcore/studio.php', ['id' => $courseid]),
    get_string('pluginname', 'local_rayeshcore'),
));
echo $OUTPUT->heading(get_string('packageworkspace_title', 'local_rayeshcore'));
if ($packages) {
    $items = [];
    foreach ($packages as $package) {
        $jobsurl = new moodle_url('/local/rayeshcore/jobs.php', ['id' => $courseid, 'package' => $package->id]);
        $item = html_writer::link($jobsurl, s($package->name));
        if ($package->objective !== null && $package->objective !== '') {
            $item .= html_writer::div(nl2br(s($package->objective)), 'text-muted small');
        }
        $items[] = $item;
    }
    echo html_writer::alist($items);
    echo $OUTPUT->paging_bar($total, $page, $perpage, $url);
} else {
    echo $OUTPUT->notification(get_string('packageworkspace_empty', 'local_rayeshcore'), \core\output\notification::NOTIFY_INFO);
}
echo $OUTPUT->heading(get_string('packageworkspace_create', 'local_rayeshcore'), 3);
$form->display();
echo $OUTPUT->footer();
