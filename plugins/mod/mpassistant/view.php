<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

use mod_mpassistant\activity;
use mod_mpassistant\assistant;
use mod_mpassistant\citation_view;
use mod_mpassistant\conversation_history;
use mod_mpassistant\feedback;
use mod_mpassistant\preview;
use mod_mpassistant\retention;

require_once(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);
$access = activity::require_view($id);
$previewtoken = optional_param('preview', '', PARAM_ALPHANUM);
$preview = $previewtoken !== '' ? preview::load($access, $previewtoken) : null;
$access['preview'] = $preview;
$instance = $access['instance'];
if (!$preview && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $event = \mod_mpassistant\event\course_module_viewed::create([
        'objectid' => $instance->id, 'context' => $access['context'],
    ]);
    $event->add_record_snapshot('mpassistant', $instance);
    $event->trigger();
}
$config = json_decode($instance->settingsjson, true, flags: JSON_THROW_ON_ERROR);
$language = $config['language'];
$viewurl = new moodle_url('/mod/mpassistant/view.php', ['id' => $id]);
$url = $preview ? new moodle_url($viewurl, ['preview' => $preview->token]) : $viewurl;
$PAGE->set_url($url);
$PAGE->set_cacheable(false);
$labels = require __DIR__ . '/labels.php';
$t = $labels[$language] ?? $labels['en'];
$policy = retention::for_activity($access['course'], $instance);
$thread = optional_param('thread', '', PARAM_ALPHANUM);
$threads = [];
$history = [];
$problem = '';
$notice = '';
$question = '';
$turnid = 0;
$savedfeedback = optional_param('feedback', 0, PARAM_INT);
$focus = optional_param('focus', $savedfeedback, PARAM_INT);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    $turnid = optional_param('turn', 0, PARAM_INT);
    if (!$turnid) {
        $question = trim(required_param('question', PARAM_RAW));
    }
}
try {
    if ($preview && !$preview->can_access($access)) {
        $problem = $t['previewunavailable'];
    } else if (assistant::blocked($access)) {
        $problem = $t['blocked'];
    } else {
        $scope = assistant::scope($access);
        if (!$scope) {
            $problem = $thread === '' || $thread === 'new' ? $t['nomaterials'] : $t['inactive'];
        } else {
            $threads = $preview ? $preview->recent($scope) : conversation_history::recent($instance, $scope);
            if ($thread === '') {
                $thread = array_key_first($threads) ?? 'new';
            }
            $history = $threads[$thread] ?? [];
            $target = $_SERVER['REQUEST_METHOD'] === 'POST' ? $turnid : $focus;
            if (!$preview && $thread !== 'new') {
                if (!$history || ($target && !in_array($target, array_column($history, 'id'), true))) {
                    $history = conversation_history::window($instance, $scope, $thread, $target);
                }
            }
            if ($thread !== 'new' && !$history) {
                if ($preview || $target || !conversation_history::owns_thread($instance, $thread)) {
                    $problem = $t['inactive'];
                } else {
                    $contextnotice = $t['newcontext'];
                }
            }
        }
    }
} catch (Throwable) {
    $problem = $t['error'];
}
if (!$problem && $turnid) {
    $choice = required_param('choice', PARAM_ALPHA);
    $comment = optional_param('comment', '', PARAM_RAW);
    $saved = $preview
        ? in_array($turnid, array_column($history, 'id'), true) && $preview->save_feedback($thread, $turnid, $choice, $comment)
        : $access['cm']->visible && feedback::save($instance, $history, $turnid, $choice, $comment);
    if ($saved) {
        redirect(new moodle_url($url, ['thread' => $thread, 'feedback' => $turnid], 'mp-turn-' . $turnid));
    }
    $notice = $t['feedbackinvalid'];
}
$day = usergetmidnight(time(), \core_date::get_server_timezone());
$limited = false;
if (!$problem && !empty($config['limit'])) {
    $limited = $preview ? $preview->limited($config['limit'], $day)
        : !has_capability('mod/mpassistant:configure', $access['context'])
            && $DB->count_records_select('mpassistant_turn', 'assistantid=? AND userid=? AND timecreated>=?',
                [$instance->id, $USER->id, $day]) >= $config['limit'];
}
if (!$problem && !$limited && !$turnid && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($question === '' || core_text::strlen($question) > 1500 || !mb_check_encoding($question, 'UTF-8')) {
        $notice = $t['invalid'];
    } else {
        try {
            $response = assistant::ask($access, $scope, $question, conversation_history::context($history, $scope));
            if ($thread === 'new') {
                $thread = bin2hex(random_bytes(16));
            }
            if ($preview) {
                $preview->remember($thread, $question, $response, $scope, $day);
            } else {
                conversation_history::remember($instance, $thread, $question, $response, $scope, $policy['expiresat'],
                    optional_param('reviewnotice', 0, PARAM_INT) === 1);
            }
        } catch (Throwable) {
            try {
                if (assistant::still_accessible($access, $scope)) {
                    $notice = $t['error'];
                } else {
                    $problem = $t['error'];
                }
            } catch (Throwable) {
                $problem = $t['error'];
            }
        }
        if (!$problem && !$notice) {
            redirect(new moodle_url($url, ['thread' => $thread], 'latest'));
        }
    }
}
// Native file authorization can change Moodle's current module. Restore the activity before rendering.
$PAGE->set_cm($access['cm'], $access['course'], $instance);
$PAGE->set_context($access['context']);
$PAGE->set_title(format_string($instance->name));
$PAGE->set_heading($access['course']->fullname);
$PAGE->requires->js(new moodle_url('/mod/mpassistant/chat.js'));
echo $OUTPUT->header();
$canconfigure = has_capability('mod/mpassistant:configure', $access['context']);
echo \local_aiquizgen\guide::script($canconfigure && !$preview ? 'teachchat' : 'chat');
if (!$preview && !$access['cm']->visible && $canconfigure) {
    echo $OUTPUT->notification($t['draft'], 'info');
}
$dir = in_array($language, ['ar', 'fa'], true) ? 'rtl' : 'ltr';
echo html_writer::start_div('mp-dialogue', ['lang' => $language, 'dir' => $dir]);
$previewurl = new moodle_url('/mod/mpassistant/preview.php', ['id' => $id]);
if ($preview) {
    echo $OUTPUT->notification($t['previewnotice'], 'info');
    echo html_writer::div(html_writer::link($viewurl, $t['previewexit']) . ' · ' . html_writer::link($previewurl, $t['previewchange']),
        'mb-3');
} else if ($canconfigure && has_capability('moodle/course:viewparticipants', $access['context']->get_course_context())) {
    echo html_writer::div(html_writer::link($previewurl, $t['preview'], ['class' => 'btn btn-outline-primary btn-sm']), 'mb-3');
}
if (!$preview && has_capability('mod/mpassistant:reviewfeedback', $access['context'])) {
    echo html_writer::div(html_writer::link(new moodle_url('/mod/mpassistant/feedback.php', ['id' => $id]),
        $t['reviewfeedback'], ['class' => 'btn btn-outline-primary btn-sm']), 'mb-3');
    if (\local_aiquizgen\moodle_plus_operations::can_view_course($access['context']->get_course_context())) {
        echo html_writer::div(html_writer::link(new moodle_url('/local/aiquizgen/operations.php',
            ['courseid' => $access['course']->id, 'activity' => $id]),
            get_string('operations_course', 'local_aiquizgen'), ['class' => 'btn btn-outline-primary btn-sm']), 'mb-3');
    }
}
if ($problem) {
    echo $OUTPUT->notification($problem, 'warning');
    if (!$preview && $canconfigure && get_config('mod_mpassistant', 'suspended_' . $instance->id)) {
        echo $OUTPUT->notification(get_string('withdrawn', 'mod_mpassistant'), 'warning');
    }
    echo html_writer::link($url, $t['retry'], ['class' => 'btn btn-outline-primary']);
} else {
    if (!$preview && $canconfigure && count($scope) !== count($config['sources'])) {
        echo $OUTPUT->notification(get_string('withdrawn', 'mod_mpassistant'), 'warning');
    }
    echo html_writer::start_div('mp-toolbar');
    echo html_writer::tag('strong', s($config['welcome'] ?: $t['welcome']), ['class' => 'mp-welcome', 'dir' => 'auto']);
    echo html_writer::link(new moodle_url($url, ['thread' => 'new']), '+ ' . $t['new'],
        ['class' => 'btn btn-outline-primary btn-sm']);
    echo html_writer::end_div();
    if ($threads) {
        echo html_writer::start_tag('details', ['class' => 'mp-recents']);
        echo html_writer::tag('summary', $t['recent']);
        echo html_writer::start_div('mp-threads');
        foreach ($threads as $key => $turns) {
            echo html_writer::link(new moodle_url($url, ['thread' => $key]), s(shorten_text($turns[0]['question'], 50)),
                ['dir' => 'auto', 'class' => 'btn btn-sm ' . ($thread === $key ? 'btn-primary' : 'btn-light')]);
        }
        echo html_writer::end_div();
        echo html_writer::end_tag('details');
    }
    echo html_writer::start_tag('details', ['class' => 'mp-privacy']);
    echo html_writer::tag('summary', $t['details']);
    echo html_writer::tag('p', $t['privacy'], ['class' => 'small text-muted']);
    $noticekey = $policy['source'] === 'legacy' ? 'retentionshort' : 'retentionterm';
    $deadline = userdate($policy['expiresat'], get_string('strftimedatetimeshort', 'langconfig'));
    echo html_writer::tag('p', s(sprintf($t[$noticekey], $policy['days']) . ' ' . sprintf($t['retentiondate'], $deadline)),
        ['class' => 'small text-muted']);
    echo html_writer::tag('p', s($t['usageprivacy'] . ' ' . $t['citationprivacy']), ['class' => 'small text-muted']);
    echo html_writer::tag('p', $t['reviewprivacy'], ['class' => 'small text-muted']);
    echo html_writer::end_tag('details');
    foreach ($history as $n => $turn) {
        if (!empty($turn['changed'])) {
            $date = userdate($turn['timecreated'], get_string('strftimedatetimeshort', 'langconfig'));
            echo html_writer::div(s(sprintf($t['materialchange'], $date)), 'mp-material-change border-top py-3 text-center');
        }
        echo html_writer::start_div('mp-turn', ['id' => 'mp-turn-' . $turn['id']]);
        if ($n === count($history) - 1) {
            echo html_writer::span('', '', ['id' => 'latest']);
        }
        echo html_writer::div(s($turn['question']), 'mp-question', ['dir' => 'auto']);
        echo html_writer::div(s($turn['answer'] ?: match ($turn['notice'] ?? '') {
                'scan_needs_review' => $t['scanneedsreview'],
                'page_outside_pdf' => $t['pageoutsidepdf'],
                'provider_unavailable' => $t['providerunavailable'],
                'provider_quota' => $t['providerquota'],
                'verified_excerpt_only' => $t['verifiedexcerptonly'],
                default => $t['unknown'],
            }), 'mp-answer', ['dir' => 'auto']);
        echo citation_view::learner_links($id, $turn, $scope, $t, $preview);
        if ($preview || $access['cm']->visible) {
            echo feedback::form($url, $thread, $turn, $t, $savedfeedback === $turn['id']);
        }
        echo html_writer::end_div();
    }
    if (!empty($contextnotice)) {
        echo $OUTPUT->notification($contextnotice, 'info');
    }
    if ($notice) {
        echo $OUTPUT->notification($notice, 'warning');
    }
    if (!$history && !$limited) {
        $suggestions = array_slice(array_filter(array_map('trim', explode("\n", $config['suggestions']))), 0, 5);
        echo html_writer::start_div('mp-starters');
        echo html_writer::tag('h3', $t['examples'], ['class' => 'h6']);
        echo html_writer::tag('p', $t['start'], ['class' => 'small text-muted']);
        echo html_writer::start_div('mp-options');
        $icons = ['list-ul', 'book', 'lightbulb-o', 'columns', 'comment-o'];
        foreach ($suggestions ?: ['contents', 'reviewtopic', 'explain', 'compare'] as $i => $item) {
            $prompt = $suggestions ? $item : $t[$item . 'q'];
            $icon = html_writer::span('', 'fa fa-' . $icons[$i], ['aria-hidden' => 'true']);
            echo html_writer::tag('button', $icon . html_writer::tag('bdi', s($suggestions ? $item : $t[$item])),
                ['type' => 'button', 'class' => 'mp-option', 'data-prompt' => s($prompt), 'title' => s($prompt)]);
        }
        echo html_writer::end_div();
        echo html_writer::end_div();
    }
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false), 'class' => 'mp-compose',
        'data-error' => $t['disconnected']]);
    $fields = ['id' => $id, 'thread' => $thread, 'sesskey' => sesskey(), 'reviewnotice' => 1];
    if ($preview) {
        $fields['preview'] = $preview->token;
    }
    foreach ($fields as $key => $value) {
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $key, 'value' => $value]);
    }
    echo html_writer::label($t['question'], 'ask-course', true, ['class' => 'visually-hidden sr-only']);
    echo html_writer::tag('textarea', s($question), ['name' => 'question', 'id' => 'ask-course', 'rows' => 2, 'placeholder' => $t['placeholder'],
        'class' => 'form-control', 'dir' => 'auto', 'required' => 'required', 'maxlength' => 1500]);
    if ($limited) {
        echo $OUTPUT->notification($t['limit'], 'info');
    } else {
        echo html_writer::start_div('mp-sendbar');
        echo html_writer::span('', 'mp-count', ['dir' => 'ltr', 'aria-hidden' => 'true']);
        echo html_writer::span($t['pending'], 'mp-progress', ['role' => 'status', 'hidden' => 'hidden']);
        echo html_writer::tag('button', html_writer::span('', 'fa fa-arrow-up', ['aria-hidden' => 'true']) . $t['ask'],
            ['type' => 'submit', 'class' => 'btn btn-primary']);
        echo html_writer::end_div();
    }
    echo html_writer::end_tag('form');
    if (!$preview) {
        echo html_writer::tag('p', $t['disclosure'], ['class' => 'mp-disclosure small text-muted']);
    }
}
echo html_writer::end_div();
echo $OUTPUT->footer();
