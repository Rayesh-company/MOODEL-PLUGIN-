<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

use mod_mpassistant\activity;
use mod_mpassistant\feedback;

require_once(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);
$access = activity::require_view($id);
require_capability('mod/mpassistant:reviewfeedback', $access['context']);
$page = max(0, optional_param('page', 0, PARAM_INT));
$instance = $access['instance'];
$config = json_decode($instance->settingsjson, true, flags: JSON_THROW_ON_ERROR);
$labels = require __DIR__ . '/labels.php';
$t = $labels[$config['language']] ?? $labels['en'];
$url = new moodle_url('/mod/mpassistant/feedback.php', ['id' => $id]);
$back = new moodle_url('/mod/mpassistant/view.php', ['id' => $id]);
$PAGE->set_url($url);
$PAGE->set_cacheable(false);
$PAGE->set_cm($access['cm'], $access['course'], $instance);
$PAGE->set_title($t['reviewfeedback']);
$PAGE->set_heading($access['course']->fullname);
[$count, $rows] = feedback::review($access, $page, 25);

echo $OUTPUT->header();
echo \local_aiquizgen\guide::script('feedback');
echo html_writer::start_div('mp-dialogue', ['lang' => $config['language'],
    'dir' => in_array($config['language'], ['fa', 'ar'], true) ? 'rtl' : 'ltr']);
echo html_writer::tag('h2', s($t['reviewfeedback']));
echo html_writer::div(html_writer::link($back, $t['retry']), 'mb-3');
if ($count === 0) {
    echo html_writer::tag('p', s($t['nofeedback']));
} else {
    $table = new html_table();
    $table->attributes['class'] = 'generaltable';
    $table->head = [s($t['feedback']), s($t['reviewcomment']), s($t['feedbackdate'])];
    foreach ($rows as $row) {
        $table->data[] = [
            s((int)$row->feedbackrating === 1 ? $t['helpful'] : $t['unhelpful']),
            html_writer::div(s($row->feedbackcomment ?? ''), 'mp-answer-feedback', ['dir' => 'auto']),
            s(userdate($row->feedbacktime)),
        ];
    }
    echo html_writer::div(html_writer::table($table), 'table-responsive');
    echo $OUTPUT->paging_bar($count, $page, 25, $url);
}
echo html_writer::end_div();
echo $OUTPUT->footer();
