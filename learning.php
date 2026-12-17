<?php
// This file is part of Moodle - http://moodle.org/
// GNU General Public License, version 3 or later.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');

use local_aiquizgen\learning_sources;
use local_aiquizgen\learning_jobs;
use local_aiquizgen\learning_retrieval;
use local_aiquizgen\learning_worker;

$id = required_param('id', PARAM_INT);
$mode = required_param('mode', PARAM_ALPHA);
if ($id == SITEID || !in_array($mode, ['transcripts', 'assistant'], true)) {
    throw new invalid_parameter_exception('Invalid learning module');
}
$course = get_course($id);
require_login($course);
if (isguestuser() || !get_config('local_aiquizgen', 'enable' . $mode)) {
    throw new moodle_exception('moduledisabled', 'local_aiquizgen');
}
$context = context_course::instance($id);
require_capability('local/aiquizgen:' . ($mode === 'transcripts' ? 'lectureview' : 'assistantuse'), $context);
$manager = has_capability('local/aiquizgen:lecturemanage', $context);
$kind = $mode === 'transcripts' ? 'media' : 'document';
$url = new moodle_url('/local/aiquizgen/learning.php', ['id' => $id, 'mode' => $mode]);
$PAGE->set_url($url);
$PAGE->set_course($course);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string($mode, 'local_aiquizgen'));
$PAGE->set_heading(format_string($course->fullname));
$str = static fn(string $key) => get_string($key, 'local_aiquizgen');
$question = '';
$selected = 'all';
if (data_submitted()) {
    require_sesskey();
    $action = required_param('action', PARAM_ALPHA);
    if ($action === 'queue') {
        require_capability('local/aiquizgen:lecturemanage', $context);
        learning_jobs::queue($id, required_param('fileid', PARAM_INT), $USER->id, $kind,
            optional_param('language', 'auto', PARAM_ALPHA));
        redirect($url, $str('sourcequeued'));
    } else if (in_array($action, ['save', 'publish', 'unpublish', 'delete'], true)) {
        require_capability('local/aiquizgen:lecturemanage', $context);
        learning_jobs::update($id, required_param('recordid', PARAM_INT), $USER->id, $kind, $action,
            optional_param('body', '', PARAM_RAW));
        redirect($url, $str('sourceupdated'));
    } else if ($action === 'query') {
        $question = trim(required_param('question', PARAM_TEXT));
        $selected = optional_param('source', 'all', PARAM_RAW_TRIMMED);
        if (mb_strlen($question) > 500) {
            throw new invalid_parameter_exception('Question too long');
        }
    } else {
        throw new invalid_parameter_exception('Unknown action');
    }
}

$sources = learning_sources::sources($id, $USER->id, $kind === 'media');
if ($selected !== 'all' && !isset($sources[$selected])) {
    throw new moodle_exception('invalidsource', 'local_aiquizgen');
}

// Plain Moodle output API, with escaped user, teacher and model content.
$begin = static function(string $action) use ($url): string {
    return html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false), 'class' => 'mb-3'])
        . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()])
        . html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'action', 'value' => $action]);
};
$button = static fn(string $text, string $class = 'btn btn-primary') =>
    html_writer::tag('button', s($text), ['type' => 'submit', 'class' => $class]);
$end = static fn() => html_writer::end_tag('form');

echo $OUTPUT->header();
echo \local_aiquizgen\guide::script($mode === 'transcripts' ? 'media' : 'chat');
echo $OUTPUT->heading($str($mode));
echo html_writer::tag('p', s($str($mode . '_intro')));

if ($manager) {
    echo $OUTPUT->heading($str('managesources'), 3);
    $options = learning_sources::options($id, $USER->id, $kind);
    if ($options) {
        echo $begin('queue');
        echo html_writer::label($str('choosesource'), 'learning-file');
        echo html_writer::select($options, 'fileid', '', false, ['id' => 'learning-file', 'class' => 'form-select mb-2']);
        if ($kind === 'media') {
            echo html_writer::label($str('transcriptlanguage'), 'learning-language');
            echo html_writer::select(['auto' => $str('languageauto'), 'fa' => 'فارسی', 'en' => 'English'],
                'language', 'auto', false, ['id' => 'learning-language', 'class' => 'form-select mb-2']);
        }
        echo $button($str('prepare')) . $end();
    } else {
        echo html_writer::tag('p', s($str('nofiles')));
    }
    $rows = $DB->get_records(learning_sources::TABLE, ['courseid' => $id, 'kind' => $kind], 'id DESC', '*', 0, 100);
    foreach ($rows as $row) {
        $file = learning_sources::live_file($row, $USER->id);
        echo html_writer::start_div('card mb-3');
        echo html_writer::start_div('card-body');
        echo html_writer::tag('h4', s($file ? $file->get_filename() : $str('stalesource')));
        echo html_writer::tag('p', s($str('status_' . $row->status)));
        if ($file && in_array($row->status, ['draft', 'published'], true)) {
            // Explicit submit button selects action; save always returns to an unpublished draft.
            echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false), 'class' => 'mb-2']);
            echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
            echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'recordid', 'value' => $row->id]);
            echo html_writer::label($str('reviewtext'), 'learning-body-' . $row->id);
            echo html_writer::tag('textarea', s($row->body), ['id' => 'learning-body-' . $row->id,
                'name' => 'body', 'rows' => 8, 'class' => 'form-control mb-2', 'required' => 'required']);
            foreach (['save' => 'btn btn-secondary me-2', 'publish' => 'btn btn-primary me-2'] as $action => $class) {
                echo html_writer::tag('button', s($str($action)), [
                    'type' => 'submit', 'name' => 'action', 'value' => $action, 'class' => $class]);
            }
            echo $end();
        }
        echo $begin('delete');
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'recordid', 'value' => $row->id]);
        echo $button($str('deletesource'), 'btn btn-outline-danger') . $end();
        echo html_writer::end_div() . html_writer::end_div();
    }
}

echo $OUTPUT->heading($str('publishedsources'), 3);
if (!$sources) {
    echo $OUTPUT->notification($str('nosources'), 'info');
} else {
    $choices = ['all' => $str('allsources')];
    foreach ($sources as $key => $source) {
        $choices[$key] = $source['name'];
    }
    echo $begin('query');
    echo html_writer::label($str('choosesource'), 'learning-source');
    echo html_writer::select($choices, 'source', $selected, false, ['id' => 'learning-source', 'class' => 'form-select mb-2']);
    echo html_writer::label($str($mode === 'assistant' ? 'askquestion' : 'searchtranscripts'), 'learning-question');
    echo html_writer::empty_tag('input', ['type' => 'text', 'name' => 'question', 'id' => 'learning-question',
        'value' => $question, 'maxlength' => 500, 'class' => 'form-control mb-2', 'required' => 'required']);
    echo $button($str($mode === 'assistant' ? 'ask' : 'search')) . $end();

    if ($question !== '') {
        $matches = learning_retrieval::rank($question, $selected === 'all' ? $sources : [$sources[$selected]]);
        $reranked = $mode === 'assistant' && $matches ? learning_worker::rerank($question, $matches) : null;
        if ($reranked !== null) {
            $matches = learning_retrieval::select($matches, $reranked);
        } else {
            $matches = array_slice($matches, 0, 3);
        }
        if (!$matches) {
            echo $OUTPUT->notification($str('noevidence'), 'info');
        } else {
            echo $OUTPUT->heading($str($reranked === null ? 'matchingexcerpts' : 'selectedevidence'), 3);
            foreach ($matches as $match) {
                echo html_writer::tag('blockquote', s($match['text']), ['style' => 'white-space:pre-wrap',
                    'class' => 'border-start ps-3 mb-2']);
                echo html_writer::tag('p', html_writer::link($match['url'], s($match['name'])));
            }
        }
    }

    if ($mode === 'transcripts') {
        foreach ($sources as $source) {
            echo html_writer::start_tag('details', ['class' => 'mb-3 border rounded p-3']);
            echo html_writer::tag('summary', s($source['name']));
            echo html_writer::tag('p', html_writer::link($source['url'], s($str('originalsource'))));
            echo html_writer::tag('pre', s($source['text']), ['style' => 'white-space:pre-wrap;overflow-wrap:anywhere']);
            echo html_writer::end_tag('details');
        }
    }
}
echo $OUTPUT->footer();
