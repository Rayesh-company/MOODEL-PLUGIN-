<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\course_jobs;
use local_rayeshcore\draft_editor;
use local_rayeshcore\studio_access;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('id', PARAM_INT);
$revisionid = required_param('revision', PARAM_INT);
$index = required_param('question', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
$context = studio_access::require_course($courseid);
require_capability('local/rayeshcore:manageartifacts', $context);

$route = ['id' => $courseid, 'revision' => $revisionid, 'question' => $index];
$url = new moodle_url('/local/rayeshcore/edit.php', $route);
$review = new moodle_url('/local/rayeshcore/review.php', ['id' => $courseid, 'revision' => $revisionid]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('draftedit_heading', 'local_rayeshcore'));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

$snapshot = draft_editor::read($courseid, $revisionid);
$question = draft_editor::question_at($snapshot['draft'], $index);
$submittedfields = [];
$validationerror = false;

if (data_submitted()) {
    require_sesskey();
    $action = required_param('action', PARAM_ALPHA);
    try {
        switch ($action) {
            case 'save':
                $submittedfields = required_param_array('fields', PARAM_RAW);
                $next = draft_editor::edit_question($courseid, $revisionid, $index, $submittedfields);
                break;
            case 'remove':
                $next = draft_editor::remove_question($courseid, $revisionid, $index);
                break;
            case 'regenerate':
                $submission = required_param('submission', PARAM_ALPHANUM);
                $jobid = course_jobs::enqueue_regeneration($courseid, $revisionid, $index, $submission);
                redirect(new moodle_url('/local/rayeshcore/jobs.php', ['id' => $courseid, 'queued' => $jobid]));
                break;
            default:
                throw new moodle_exception('draftedit_invalid', 'local_rayeshcore');
        }
    } catch (moodle_exception $exception) {
        if ($action === 'save' && $exception->errorcode === 'draftedit_invalid') {
            $validationerror = true;
        } else if ($exception->errorcode !== 'draftedit_conflict') {
            throw $exception;
        } else {
            $history = draft_editor::history($courseid, $revisionid);
            $latest = reset($history);
            redirect(
                new moodle_url($review, ['revision' => $latest->id]),
                get_string('draftedit_conflict', 'local_rayeshcore'),
                null,
                \core\output\notification::NOTIFY_WARNING,
            );
        }
    }
    if (!$validationerror) {
        redirect(
            new moodle_url($review, ['revision' => $next->id]),
            get_string('draftedit_saved', 'local_rayeshcore'),
            null,
            \core\output\notification::NOTIFY_SUCCESS,
        );
    }
}

echo $OUTPUT->header();
echo html_writer::tag('p', html_writer::link($review, get_string('draftedit_back', 'local_rayeshcore')));
echo $OUTPUT->heading(get_string('draftedit_heading', 'local_rayeshcore'));
if ($validationerror) {
    echo html_writer::tag('p', s(get_string('draftedit_invalid', 'local_rayeshcore')),
        ['class' => 'alert alert-danger', 'id' => 'draftedit-error', 'role' => 'alert', 'tabindex' => '-1', 'autofocus' => 'autofocus']);
}
echo html_writer::tag('blockquote', s($question['evidence']['quote']));
echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out_omit_querystring()]);
foreach ($route + ['sesskey' => sesskey(), 'submission' => bin2hex(random_bytes(24))] as $name => $value) {
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
}
foreach (draft_editor::fields($question) as $key => $field) {
    $id = 'draftedit-' . $key;
    $name = 'fields[' . $key . ']';
    $value = $submittedfields[$key] ?? $field['value'];
    echo html_writer::start_div('mb-3');
    echo html_writer::label(s($field['label']), $id);
    if (isset($field['options'])) {
        echo html_writer::select($field['options'], $name, $value, false, ['id' => $id, 'class' => 'form-select']);
    } else {
        $attributes = ['id' => $id, 'name' => $name, 'class' => 'form-control', 'maxlength' => $field['limit']];
        if ($key === 'mark') {
            echo html_writer::empty_tag('input', $attributes + ['type' => 'number', 'min' => '.001', 'max' => '100',
                'step' => '.001', 'required' => 'required', 'value' => $value]);
        } else if ($field['limit'] > 255) {
            echo html_writer::tag('textarea', s($value), $attributes + ['rows' => 3]);
        } else {
            echo html_writer::empty_tag('input', $attributes + ['type' => 'text', 'value' => $value]);
        }
    }
    echo html_writer::end_div();
}
$actions = ['save' => 'btn-primary', 'regenerate' => 'btn-secondary'];
if (count($snapshot['draft']['questions']) > 1) {
    $actions['remove'] = 'btn-outline-danger';
}
echo html_writer::start_div('d-flex flex-wrap gap-2');
foreach ($actions as $action => $buttonclass) {
    $attributes = [
        'class' => 'btn ' . $buttonclass, 'type' => 'submit', 'name' => 'action', 'value' => $action,
    ];
    if ($action !== 'save') {
        $attributes['formnovalidate'] = 'formnovalidate';
    }
    echo html_writer::tag('button', s(get_string('draftedit_' . $action, 'local_rayeshcore')), $attributes);
}
echo html_writer::end_div();
echo html_writer::end_tag('form');
echo $OUTPUT->footer();
