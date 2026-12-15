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
$courseid = (int) $access['course']->id;
$canconfigure = has_all_capabilities(['moodle/course:manageactivities', 'mod/rayeshassistant:configure'], $context);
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

$invalidquestion = get_string('invalidquestion', 'mod_rayeshassistant');
if ($sources) {
    $PAGE->requires->js_amd_inline(<<<'JS'
        const question = document.getElementById('assistant-question');
        const encoder = new TextEncoder();
        const validate = () => {
            // Textarea newlines are submitted as CRLF. Match the server's PHP trim().
            const value = question.value.replace(/\n/g, '\r\n').replace(/^[\x00\t\n\v\r ]+|[\x00\t\n\v\r ]+$/g, '');
            const valid = value.length > 0 && !value.includes('\0') &&
                encoder.encode(value).length <= Number(question.dataset.maxBytes);
            question.setCustomValidity(valid || question.value === '' ? '' : question.dataset.invalidQuestion);
        };
        question.addEventListener('input', validate);
        validate();
        JS);
}

echo $OUTPUT->header();
echo html_writer::start_div('rayesh-assistant my-3');
echo html_writer::start_tag('header', ['class' => 'pb-3 mb-4 border-bottom']);
echo $OUTPUT->heading(format_string($instance->name, true, ['context' => $context]));
echo html_writer::tag('p', s(get_string('mode_' . $instance->mode, 'mod_rayeshassistant')), ['class' => 'text-body-secondary mb-0']);
echo html_writer::end_tag('header');
if ($error) {
    echo html_writer::tag('p', s($invalidquestion),
        ['class' => 'alert alert-danger', 'role' => 'alert', 'id' => 'assistant-error', 'tabindex' => '-1', 'autofocus' => 'autofocus']);
}
if ($sources) {
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => (new moodle_url('/mod/rayeshassistant/view.php'))->out(false),
        'class' => 'card card-body p-3 p-md-4 mb-4']);
    foreach (['id' => $cmid, 'sesskey' => sesskey()] as $name => $value) {
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
    }
    echo html_writer::label(get_string('question', 'mod_rayeshassistant'), 'assistant-question', false, ['class' => 'fw-semibold']);
    echo html_writer::tag('p', s(get_string('approvedsourceinfo', 'mod_rayeshassistant') . ' '
        . get_string('questionbytelimit', 'mod_rayeshassistant') . ' '
        . get_string('followupquestionhelp', 'mod_rayeshassistant')),
        ['class' => 'small text-body-secondary mb-2', 'id' => 'assistant-question-help']);
    $attributes = ['id' => 'assistant-question', 'name' => 'question', 'dir' => 'auto', 'rows' => 3,
        'class' => 'form-control mb-3', 'required' => 'required', 'data-max-bytes' => answer::MAX_QUESTION_BYTES,
        'data-invalid-question' => $invalidquestion,
        'placeholder' => get_string('questionexample', 'mod_rayeshassistant'),
        'aria-describedby' => $error ? 'assistant-error assistant-question-help' : 'assistant-question-help'];
    if ($error) {
        $attributes['aria-invalid'] = 'true';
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
} else {
    echo html_writer::start_tag('section', ['class' => 'card card-body p-3 p-md-4 mb-4']);
    echo $OUTPUT->heading(get_string('setupheading', 'mod_rayeshassistant'), 3, 'h5');
    echo html_writer::tag('p', s(get_string($canconfigure ? 'setupteacher' : 'setuplearner', 'mod_rayeshassistant')),
        ['class' => $canconfigure ? '' : 'mb-0']);
    if ($canconfigure) {
        echo html_writer::div(html_writer::link(new moodle_url('/course/modedit.php', ['update' => $cmid, 'return' => 1]),
            get_string('setupaction', 'mod_rayeshassistant'), ['class' => 'btn btn-primary']));
    }
    echo html_writer::end_tag('section');
}
if ($response !== null) {
    conversation_history::remember($cmid, $question, $response);
    $response = answer::release_buffered($cmid, $response);
    if ($generatedpilot && !$references && $response['status'] === 'unavailable') {
        $response += ['reason' => 'explain_unavailable'];
    }
    echo html_writer::start_div('card card-body p-3 p-md-4 mb-4');
    echo answer_output::render($cmid, $response);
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
}
$history = conversation_history::read($cmid);
if ($history) {
    echo $OUTPUT->heading(get_string('conversationhistory', 'mod_rayeshassistant'), 2);
    foreach ($history as $index => $turn) {
        echo html_writer::tag('details',
            html_writer::tag('summary', s($turn['question']), ['dir' => 'auto'])
                . html_writer::tag('p', s(userdate($turn['timecreated'])))
                . answer_output::render($cmid, $turn['response'], "assistant-history-$index"),
            ['class' => 'mb-3']);
    }
}
echo html_writer::end_div();
echo $OUTPUT->footer();
