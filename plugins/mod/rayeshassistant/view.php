<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use mod_rayeshassistant\activity;
use mod_rayeshassistant\answer;
use mod_rayeshassistant\answer_output;
use mod_rayeshassistant\conversation_history;
use mod_rayeshassistant\generated_explain;

require_once(__DIR__ . '/../../config.php');

$cmid = required_param('id', PARAM_INT);
$access = activity::require_view($cmid);
$instance = $access['instance'];
$context = $access['context'];
$PAGE->set_url(new moodle_url('/mod/rayeshassistant/view.php', ['id' => $cmid]));
$PAGE->set_pagelayout('incourse');
$PAGE->set_cacheable(false);
$PAGE->set_title(format_string($instance->name, true, ['context' => $context]));
$PAGE->set_heading(format_string($access['course']->fullname, true, ['context' => $context]));
$PAGE->set_activity_record($instance);
$sources = activity::publication_ids((int) $instance->id);
$generatedpilot = $instance->mode === 'explain' && generated_explain::pilot_publication($cmid) !== null;
$question = '';
$response = null;
$error = false;
$references = false;
if (data_submitted()) {
    require_sesskey();
    $action = optional_param('assistantaction', 'explain', PARAM_ALPHA);
    if ($action === 'poll') {
        $response = answer::poll($cmid);
    } else {
        $question = required_param('question', PARAM_RAW);
        $references = $generatedpilot && $action === 'references';
        try {
            $response = answer::prepare($cmid, $question, references: $references, defer: $generatedpilot);
        } catch (moodle_exception $exception) {
            if ($exception->errorcode !== 'invalidquestion') {
                throw $exception;
            }
            $question = \core_text::substr($question, 0, answer::MAX_QUESTION_BYTES);
            $error = true;
        }
    }
}
if ($response === null && $generatedpilot && generated_explain::has_pending($cmid)) {
    $response = answer::outcome('pending', 'explain');
}

echo $OUTPUT->header();
echo html_writer::start_div('rayesh-assistant');
echo html_writer::tag('p', s(get_string('currentmode', 'mod_rayeshassistant',
    get_string('mode_' . $instance->mode, 'mod_rayeshassistant'))), ['class' => 'text-muted small mb-1']);
echo html_writer::tag('p', s(get_string($sources ? 'approvedsourceinfo' : 'nosources', 'mod_rayeshassistant')),
    ['class' => 'mb-4']);
if ($response !== null) {
    conversation_history::remember($cmid, $question, $response);
    echo html_writer::start_div('card mb-4');
    echo html_writer::start_div('card-body');
    $response = answer::release_buffered($cmid, $response);
    if ($generatedpilot && !$references && $response['status'] === 'unavailable') {
        $response += ['reason' => 'explain_unavailable'];
    }
    echo answer_output::render($response, $error ? null : 'assistant-response');
    if ($generatedpilot && $response['status'] !== 'protected' && generated_explain::has_pending($cmid)) {
        echo html_writer::start_tag('form', [
            'method' => 'post', 'action' => $PAGE->url->out_omit_querystring(false),
            'data-region' => 'assistant-pending',
        ]);
        foreach (['id' => $cmid, 'sesskey' => sesskey(), 'assistantaction' => 'poll'] as $name => $value) {
            echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
        }
        echo html_writer::tag('button', s(get_string('checkanswer', 'mod_rayeshassistant')), [
            'type' => 'submit', 'class' => 'btn btn-outline-primary',
        ]);
        echo html_writer::end_tag('form');
    }
    echo html_writer::end_div();
    echo html_writer::end_div();
}
if ($sources) {
    if ($error) {
        echo html_writer::tag('p', s(get_string('invalidquestion', 'mod_rayeshassistant')),
            ['class' => 'alert alert-danger', 'role' => 'alert', 'id' => 'assistant-error',
                'tabindex' => '-1', 'autofocus' => 'autofocus']);
    }
    echo html_writer::start_tag('form', [
        'method' => 'post', 'action' => $PAGE->url->out_omit_querystring(false),
        'class' => 'mb-4',
    ]);
    foreach (['id' => $cmid, 'sesskey' => sesskey()] as $name => $value) {
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
    }
    echo html_writer::label(get_string('question', 'mod_rayeshassistant'), 'assistant-question', false, ['class' => 'fw-semibold']);
    $attributes = ['id' => 'assistant-question', 'name' => 'question', 'dir' => 'auto', 'rows' => 2,
        'class' => 'form-control mb-3', 'required' => 'required', 'maxlength' => answer::MAX_QUESTION_BYTES];
    if ($error) {
        $attributes += ['aria-invalid' => 'true', 'aria-describedby' => 'assistant-error'];
    }
    echo html_writer::tag('textarea', s($question), $attributes);
    if ($generatedpilot) {
        echo html_writer::start_div('d-flex flex-wrap gap-2');
        echo html_writer::tag('button', s(get_string('generateexplanation', 'mod_rayeshassistant')), [
            'type' => 'submit', 'class' => 'btn btn-primary', 'name' => 'assistantaction', 'value' => 'explain',
        ]);
        echo html_writer::tag('button', s(get_string('findreferences', 'mod_rayeshassistant')), [
            'type' => 'submit', 'class' => 'btn btn-outline-secondary', 'name' => 'assistantaction', 'value' => 'references',
        ]);
        echo html_writer::end_div();
    } else {
        $actionlabel = $instance->mode === 'hints' ? 'askhint' : 'ask';
        echo html_writer::tag('button', s(get_string($actionlabel, 'mod_rayeshassistant')),
            ['type' => 'submit', 'class' => 'btn btn-primary']);
    }
    echo html_writer::end_tag('form');
}
$history = conversation_history::read($cmid);
if ($history) {
    echo html_writer::start_tag('details', ['class' => 'border-top pt-3']);
    echo html_writer::tag('summary', s(get_string('conversationhistory', 'mod_rayeshassistant')), ['class' => 'fw-semibold']);
    foreach ($history as $turn) {
        echo html_writer::tag('details',
            html_writer::tag('summary', s($turn['question']), ['dir' => 'auto'])
                . html_writer::tag('p', s(userdate($turn['timecreated'])))
                . answer_output::render($turn['response'], null),
            ['class' => 'mt-3']);
    }
    echo html_writer::end_tag('details');
}
echo html_writer::end_div();
echo $OUTPUT->footer();
