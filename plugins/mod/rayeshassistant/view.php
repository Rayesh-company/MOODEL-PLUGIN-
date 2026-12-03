<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use mod_rayeshassistant\activity;
use mod_rayeshassistant\answer;
use mod_rayeshassistant\answer_output;
use mod_rayeshassistant\conversation_history;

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
$question = '';
$response = null;
$error = false;
if (data_submitted()) {
    require_sesskey();
    $question = required_param('question', PARAM_RAW);
    try {
        $response = answer::ask($cmid, $question);
    } catch (moodle_exception $exception) {
        if ($exception->errorcode !== 'invalidquestion') {
            throw $exception;
        }
        $question = \core_text::substr($question, 0, answer::MAX_QUESTION_BYTES);
        $error = true;
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($instance->name, true, ['context' => $context]));
echo html_writer::tag('p', s(get_string('currentmode', 'mod_rayeshassistant',
    get_string('mode_' . $instance->mode, 'mod_rayeshassistant'))));
echo html_writer::tag('p', s(get_string($sources ? 'approvedsourceinfo' : 'nosources', 'mod_rayeshassistant')));
if ($error) {
    echo html_writer::tag('p', s(get_string('invalidquestion', 'mod_rayeshassistant')),
        ['class' => 'alert alert-danger', 'role' => 'alert', 'id' => 'assistant-error', 'tabindex' => '-1', 'autofocus' => 'autofocus']);
}
if ($sources) {
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => (new moodle_url('/mod/rayeshassistant/view.php'))->out(false)]);
    foreach (['id' => $cmid, 'sesskey' => sesskey()] as $name => $value) {
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
    }
    echo html_writer::label(get_string('question', 'mod_rayeshassistant'), 'assistant-question');
    $attributes = ['id' => 'assistant-question', 'name' => 'question', 'dir' => 'auto', 'rows' => 3,
        'class' => 'form-control mb-3', 'required' => 'required', 'maxlength' => answer::MAX_QUESTION_BYTES];
    if ($error) {
        $attributes += ['aria-invalid' => 'true', 'aria-describedby' => 'assistant-error'];
    }
    echo html_writer::tag('textarea', s($question), $attributes);
    echo html_writer::tag('button', s(get_string('ask', 'mod_rayeshassistant')), ['type' => 'submit', 'class' => 'btn btn-primary']);
    echo html_writer::end_tag('form');
}
if ($response !== null) {
    conversation_history::remember($cmid, $question, $response);
    $response = answer::release_buffered($cmid, $response);
    echo answer_output::render($response);
}
$history = conversation_history::read($cmid);
if ($history) {
    echo $OUTPUT->heading(get_string('conversationhistory', 'mod_rayeshassistant'), 2);
    foreach ($history as $turn) {
        echo html_writer::tag('details',
            html_writer::tag('summary', s($turn['question']), ['dir' => 'auto'])
                . html_writer::tag('p', s(userdate($turn['timecreated'])))
                . answer_output::render($turn['response'], null),
            ['class' => 'mb-3']);
    }
}
echo $OUTPUT->footer();
