<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

use mod_mpassistant\activity;
use mod_mpassistant\preview;

require_once(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);
$access = activity::require_view($id);
$instance = $access['instance'];
$viewurl = new moodle_url('/mod/mpassistant/view.php', ['id' => $id]);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    $preview = preview::start($access, required_param('learnerid', PARAM_INT));
    redirect(new moodle_url($viewurl, ['preview' => $preview->token]));
}
preview::require_teacher($access);

$config = json_decode($instance->settingsjson, true, flags: JSON_THROW_ON_ERROR);
$language = $config['language'];
$labels = require __DIR__ . '/labels.php';
$t = $labels[$language] ?? $labels['en'];
$url = new moodle_url('/mod/mpassistant/preview.php', ['id' => $id]);
$PAGE->set_url($url);
$PAGE->set_cacheable(false);
$PAGE->set_cm($access['cm'], $access['course'], $instance);
$PAGE->set_title($t['preview']);
$PAGE->set_heading($access['course']->fullname);
$learners = preview::learners($access);

echo $OUTPUT->header();
echo \local_aiquizgen\guide::script('preview');
echo html_writer::start_div('mp-dialogue', ['lang' => $language, 'dir' => in_array($language, ['ar', 'fa'], true) ? 'rtl' : 'ltr']);
echo html_writer::div(html_writer::link($viewurl, $t['retry']), 'mb-3');
echo html_writer::tag('h2', s($t['preview']));
echo html_writer::tag('p', s($t['previewchoose']));
if ($learners) {
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out_omit_querystring()]);
    foreach (['id' => $id, 'sesskey' => sesskey()] as $name => $value) {
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
    }
    echo html_writer::label($t['previewlearner'], 'mp-preview-learner');
    echo html_writer::select($learners, 'learnerid', '', ['' => $t['previewselect']], [
        'id' => 'mp-preview-learner', 'required' => 'required', 'class' => 'form-select', 'dir' => 'auto',
    ]);
    echo html_writer::tag('button', s($t['preview']), ['type' => 'submit', 'class' => 'btn btn-primary mt-2']);
    echo html_writer::end_tag('form');
} else {
    echo $OUTPUT->notification($t['previewempty'], 'info');
}
echo html_writer::end_div();
echo $OUTPUT->footer();
