<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

use local_aiquizgen\moodle_plus_operations;
use mod_mpassistant\citation_view;
use mod_mpassistant\history_report;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('courseid', PARAM_INT);
$learner = required_param('learner', PARAM_INT);
$activity = optional_param('activity', 0, PARAM_INT);
$thread = optional_param('thread', '', PARAM_ALPHANUM);
$days = optional_param('days', 30, PARAM_INT);
$days = in_array($days, [0, ...moodle_plus_operations::WINDOWS], true) ? $days : 30;
$page = max(0, optional_param('page', 0, PARAM_INT));
$course = get_course($courseid);
require_login($course, false);
$t = static fn($key, $value = null) => get_string('review_' . $key, 'mod_mpassistant', $value);
$url = new moodle_url('/mod/mpassistant/review.php', [
    'courseid' => $courseid, 'learner' => $learner, 'activity' => $activity, 'days' => $days, 'thread' => $thread,
]);
$report = history_report::read($course, $learner, $activity, $thread, $days, $page);
$PAGE->set_context(context_course::instance($courseid));
$PAGE->set_url($url);
$PAGE->set_pagelayout('incourse');
$PAGE->set_cacheable(false);
$PAGE->set_title($t('title'));
$PAGE->set_heading($course->fullname);

$back = new moodle_url('/local/aiquizgen/operations.php', ['courseid' => $courseid, 'activity' => $activity,
    'detail' => 1, 'days' => $days ?: 30]);
$labels = require __DIR__ . '/labels.php';
$lang = substr(current_language(), 0, 2);
$labels = $labels[$lang] ?? $labels['en'];

echo $OUTPUT->header();
echo \local_aiquizgen\guide::script('learners');
echo html_writer::start_div('mp-dialogue');
echo $OUTPUT->heading($t('title'));
echo html_writer::div(html_writer::link($back, $t('back')), 'mb-2');
echo html_writer::tag('h3', s(fullname($report['account'])), ['dir' => 'auto']);
echo html_writer::tag('p', s($t('retained')), ['class' => 'text-muted']);

$subjects = [0 => $t('allassistants')];
foreach ($report['activities'] as $cm) {
    $subjects[$cm->id] = format_string($cm->name, true, ['context' => $cm->context]);
}
$periods = [0 => $t('allretained')] + array_combine(moodle_plus_operations::WINDOWS,
    array_map(static fn($n) => $t('lastdays', $n), moodle_plus_operations::WINDOWS));
echo html_writer::start_tag('form', ['method' => 'get', 'action' => $url->out_omit_querystring(),
    'class' => 'd-flex flex-wrap gap-3 align-items-end mb-4']);
foreach (['courseid' => $courseid, 'learner' => $learner] as $name => $value) {
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
}
echo html_writer::div(html_writer::label($t('assistant'), 'mp-history-activity', true, ['class' => 'd-block']) .
    html_writer::select($subjects, 'activity', $activity, false, ['id' => 'mp-history-activity', 'class' => 'form-select']));
echo html_writer::div(html_writer::label($t('period'), 'mp-history-days', true, ['class' => 'd-block']) .
    html_writer::select($periods, 'days', $days, false, ['id' => 'mp-history-days', 'class' => 'form-select']));
echo html_writer::tag('button', get_string('filter'), ['type' => 'submit', 'class' => 'btn btn-primary']);
echo html_writer::end_tag('form');

if ($thread !== '') {
    $unfiltered = new moodle_url($url);
    $unfiltered->remove_params('thread');
    echo html_writer::div(html_writer::link($unfiltered, $t('allthreads'), ['class' => 'btn btn-outline-primary btn-sm']), 'mb-3');
}
if (!$report['results']) {
    echo $OUTPUT->notification($t('empty'), 'info');
}
foreach ($report['results'] as $row) {
    $turn = $row['record'];
    $response = $row['response'];
    echo html_writer::start_tag('article', ['class' => 'mp-turn border-top pt-3']);
    echo html_writer::div(html_writer::tag('bdi', s($row['activity'])) . ' · ' . s(userdate($turn->timecreated)),
        'small text-muted');
    echo html_writer::div(s($t('expires', userdate($turn->expiresat, get_string('strftimedatetimeshort', 'langconfig')))),
        'small text-muted');
    if ($thread === '') {
        $onlythread = new moodle_url($url, ['thread' => $turn->thread]);
        echo html_writer::link($onlythread, $t('samethread'), ['class' => 'small']);
    }
    echo html_writer::div(s($turn->question), 'mp-question', ['dir' => 'auto']);
    if (!$response) {
        echo html_writer::div(s($t('withdrawn')), 'mp-answer text-muted', ['dir' => 'auto']);
    } else {
        echo html_writer::div(s($response['answer'] ?: match ($response['notice'] ?? '') {
                'scan_needs_review' => $labels['scanneedsreview'],
                'page_outside_pdf' => $labels['pageoutsidepdf'],
                'provider_unavailable' => $labels['providerunavailable'],
                'provider_quota' => $labels['providerquota'],
                'verified_excerpt_only' => $labels['verifiedexcerptonly'],
                default => $labels['unknown'],
            }), 'mp-answer', ['dir' => 'auto']);
        echo citation_view::render($response['citations'], $row['scope'], $labels);
        if ($turn->feedbackrating !== null) {
            $rating = (int)$turn->feedbackrating === 1 ? $labels['helpful'] : $labels['unhelpful'];
            $comment = $turn->feedbackcomment ? html_writer::div(s($turn->feedbackcomment), 'mp-answer-feedback', ['dir' => 'auto']) : '';
            echo html_writer::div(html_writer::tag('strong', s($rating)) . $comment, 'mp-ref');
        }
    }
    echo html_writer::end_tag('article');
}
echo $OUTPUT->paging_bar($report['count'], $report['page'], $report['pagesize'], $url);
echo html_writer::end_div();
echo $OUTPUT->footer();
