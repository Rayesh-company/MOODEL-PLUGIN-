<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\source_lifecycle;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('id', PARAM_INT);
$sourceid = optional_param('source', 0, PARAM_INT);
$page = max(0, optional_param('page', 0, PARAM_INT));
$perpage = 50;
$course = get_course($courseid);
require_login($course, false);
$context = source_lifecycle::require_manage($courseid);
$overview = new moodle_url('/local/rayeshcore/sources.php', ['id' => $courseid]);
$url = $sourceid ? new moodle_url($overview, ['source' => $sourceid]) : $overview;
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('sourcelifecycleheading', 'local_rayeshcore'));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

if (data_submitted() && $sourceid && optional_param('withdraw', false, PARAM_BOOL)) {
    require_sesskey();
    source_lifecycle::withdraw($courseid, $sourceid);
    redirect($url, get_string('sourcewithdrawsaved', 'local_rayeshcore'), null, \core\output\notification::NOTIFY_SUCCESS);
}

$formatstatus = static fn(stdClass $source): string =>
    get_string('sourcelifecycle_' . ($source->withdrawnreason ?? 'active'), 'local_rayeshcore');
$list = $sourceid ? null : source_lifecycle::list_course($courseid, $page * $perpage, $perpage);
$impact = $sourceid ? source_lifecycle::impact($courseid, $sourceid, $page * $perpage, $perpage) : null;

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('sourcelifecycleheading', 'local_rayeshcore'));
if ($list) {
    echo html_writer::tag('p', html_writer::link(
        new moodle_url('/local/rayeshcore/studio.php', ['id' => $courseid]),
        get_string('sourcesheading', 'local_rayeshcore'),
    ));
    if (!$list['records']) {
        echo $OUTPUT->notification(get_string('sourcelifecycleempty', 'local_rayeshcore'), \core\output\notification::NOTIFY_INFO);
    } else {
        $table = new html_table();
        $table->head = [
            get_string('sourcelifecyclerevision', 'local_rayeshcore'),
            get_string('sourcelifecyclestate', 'local_rayeshcore'),
            get_string('timecreated'),
        ];
        foreach ($list['records'] as $source) {
            $label = get_string('sourcelifecycleid', 'local_rayeshcore', $source->id);
            if ($source->filename !== null) {
                $label .= ' · ' . $source->filename;
            }
            $table->data[] = [
                html_writer::link(new moodle_url($overview, ['source' => $source->id]), s($label)),
                s($formatstatus($source)),
                s(userdate($source->timecreated)),
            ];
        }
        echo html_writer::table($table);
    }
    echo $OUTPUT->paging_bar($list['total'], $page, $perpage, $overview);
}
if ($impact) {
    $source = $impact['source'];
    echo html_writer::tag('p', html_writer::link($overview, get_string('sourcelifecycleheading', 'local_rayeshcore')));
    echo $OUTPUT->heading(get_string('sourcelifecycleid', 'local_rayeshcore', $sourceid), 3);
    echo html_writer::tag('p', s($formatstatus($source)));
    if ($source->timewithdrawn === null) {
        if ($source->filename !== null) {
            echo html_writer::tag('p', s($source->filename));
        }
        echo html_writer::tag('p', s(get_string('sourcewithdrawdescription', 'local_rayeshcore')));
        echo $OUTPUT->single_button(
            new moodle_url($url, ['withdraw' => 1]),
            get_string('sourcewithdrawbutton', 'local_rayeshcore'),
            'post',
        );
    } else {
        echo html_writer::tag('p', s(userdate($source->timewithdrawn)));
    }
    echo html_writer::tag('p', s(get_string('sourcelifecyclepublicationpolicy', 'local_rayeshcore')));
    echo html_writer::tag('p', s(get_string('sourcelifecycleretrieval', 'local_rayeshcore')));

    $render = static function (string $group, array $rows, callable $row) use ($OUTPUT, $impact): void {
        echo $OUTPUT->heading(get_string('sourcelifecycle' . $group, 'local_rayeshcore', $impact['totals'][$group]), 3);
        if ($rows) {
            echo html_writer::alist(array_map($row, $rows));
        }
    };
    $render('jobs', $impact['jobs'], static fn(stdClass $job): string =>
        s(get_string('sourcelifecyclejob', 'local_rayeshcore', (object) [
            'id' => $job->id, 'state' => $job->state,
            'receipt' => $job->backendid ?? get_string('sourcelifecyclenoreceipt', 'local_rayeshcore'),
        ])));
    $render('revisions', $impact['revisions'], static fn(stdClass $revision): string =>
        s(get_string('sourcelifecycleartifact', 'local_rayeshcore', $revision->id)));
    $render('publications', $impact['publications'], static fn(stdClass $publication): string =>
        s(get_string('sourcelifecyclepublication', 'local_rayeshcore', (object) [
            'id' => $publication->id, 'revision' => $publication->revisionid,
            'state' => get_string('sourcelifecyclepub_' . $publication->status, 'local_rayeshcore'),
        ])));
    echo $OUTPUT->paging_bar(max($impact['totals']), $page, $perpage, $url);
}
echo $OUTPUT->footer();
