<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

use local_aiquizgen\moodle_plus_outputs;
use local_aiquizgen\moodle_plus_study;

require_once(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);
$item = required_param('item', PARAM_INT);
$language = required_param('language', PARAM_ALPHA);
$cm = get_coursemodule_from_id('page', $id, 0, false, MUST_EXIST);
$course = get_course($cm->course);
require_login($course, false, $cm);
$context = context_module::instance($id);
require_capability('mod/page:view', $context);
$PAGE->set_url(moodle_plus_study::url($id, $item, $language));
$PAGE->set_cacheable(false);
$excerpt = (new moodle_plus_outputs($course))->study_excerpt($cm, $item, $language);
if (!$excerpt) {
    http_response_code(404);
    header('Cache-Control: no-store');
    echo s(get_string('filenotfound', 'error'));
    exit;
}
$labels = moodle_plus_study::labels($language);
$PAGE->set_cm($cm, $course);
$PAGE->set_context($context);
$PAGE->set_title($labels['source']);
$PAGE->set_heading($course->fullname);
$back = new moodle_url('/mod/page/view.php', ['id' => $id], 'practice-' . $item);
echo $OUTPUT->header();
echo html_writer::start_div('card card-body', ['dir' => in_array($language, ['ar', 'fa'], true) ? 'rtl' : 'ltr']);
echo html_writer::tag('blockquote', s($excerpt['citation']), ['class' => 'mb-4', 'style' => 'text-align:start;overflow-wrap:anywhere']);
echo html_writer::div(html_writer::link($excerpt['url'], $labels['open'], ['class' => 'btn btn-primary']) .
    html_writer::link($back, $labels['back'], ['class' => 'btn btn-link']));
echo html_writer::end_div();
echo $OUTPUT->footer();
