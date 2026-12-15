<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\release_authorization;
use local_rayeshcore\studio_access;
use local_rayeshcore\transcript_editor;
use local_rayeshcore\transcript_files;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('id', PARAM_INT);
$revisionid = required_param('revision', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
$context = studio_access::require_course($courseid);
$review = transcript_editor::read($courseid, $revisionid);
$revision = $review['revision'];
$draft = $review['draft'];
$history = transcript_editor::history($revision);
$latest = $revisionid === (int) array_key_first($history);
$canedit = has_capability('local/rayeshcore:manageartifacts', $context);
$canapprove = has_capability('local/rayeshcore:approve', $context);
$canrelease = has_capability('local/rayeshcore:release', $context);
if (optional_param('download', false, PARAM_BOOL)) {
    if (!$canedit && !$canapprove && !$canrelease) {
        require_capability('local/rayeshcore:manageartifacts', $context);
    }
    require_once($CFG->libdir . '/filelib.php');
    $files = transcript_files::render($draft);
    send_file($files[transcript_files::TEXT], transcript_files::TEXT, 0, 0, true, true, 'text/plain');
}
$params = ['id' => $courseid, 'revision' => $revisionid];
$url = new moodle_url('/local/rayeshcore/transcript.php', $params);
$status = optional_param('saved', false, PARAM_BOOL) ? 'transcriptsaved' : null;
$error = null;
$fields = [];
if (data_submitted()) {
    require_sesskey();
    $action = required_param('action', PARAM_ALPHA);
    try {
        if ($action === 'save') {
            $fields = required_param_array('fields', PARAM_RAW);
            $next = transcript_editor::save($courseid, $revisionid, $fields);
            redirect(new moodle_url($url, ['revision' => $next->id, 'saved' => true]));
        }
        if ($action === 'index') {
            \local_rayeshcore\course_knowledge::index_transcript_source($courseid, $revisionid);
            redirect(new moodle_url('/local/rayeshcore/knowledge.php', ['id' => $courseid]),
                get_string('courseknowledgeindexed', 'local_rayeshcore'));
        }
        if ($action !== 'approve') {
            throw new moodle_exception('processinginvalid', 'local_rayeshcore');
        }
        release_authorization::approve($courseid, $revisionid, required_param('hash', PARAM_ALPHANUM), 'transcript');
        redirect(new moodle_url($url, ['approved' => true]));
    } catch (moodle_exception $exception) {
        if (!in_array($exception->errorcode, ['processinginvalid', 'draftedit_conflict', 'releasechanged', 'transcriptneedsreview'], true)) {
            throw $exception;
        }
        $error = $exception->errorcode;
        // A concurrent edit can make a revision read-only while its form is being submitted.
        $history = transcript_editor::history($revision);
        $latest = $revisionid === (int) array_key_first($history);
    }
}
$approval = null;
if ($latest && ($canapprove || $canrelease)) {
    try {
        $approval = release_authorization::approval_for($courseid, $revisionid, 'transcript');
    } catch (moodle_exception $exception) {
        if ($exception->errorcode !== 'releasechanged') {
            throw $exception;
        }
        $history = transcript_editor::history($revision);
        $latest = false;
        $error = $error ?? 'releasechanged';
    }
}
if ($approval && optional_param('approved', false, PARAM_BOOL)) {
    $status = 'transcriptapproved';
}
$heading = get_string('transcriptview', 'local_rayeshcore');
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title($heading);
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));
$PAGE->requires->js_amd_inline(<<<'JS'
require([], function() {
    const player = document.getElementById('rayesh-transcript-audio');
    document.querySelectorAll('button[data-transcript-time]').forEach((button) => {
        button.disabled = false;
        button.addEventListener('click', () => {
            const seek = () => { player.currentTime = Number(button.dataset.transcriptTime) / 1000; };
            if (player.readyState) {
                seek();
            } else {
                player.addEventListener('loadedmetadata', seek, {once: true});
                player.load();
            }
            player.focus();
        });
    });
    document.querySelectorAll('select[data-transcript-language-for]').forEach((select) => {
        select.addEventListener('change', () => {
            if (select.value === 'en' || select.value === 'fa') {
                document.getElementById(select.dataset.transcriptLanguageFor).lang = select.value;
            }
        });
    });
});
JS);

$time = static fn(int $ms): string => sprintf('%02d:%02d.%03d', intdiv($ms, 60000), intdiv($ms % 60000, 1000), $ms % 1000);
$interval = static fn(array $range): string => $time($range['startMs']) . ' – ' . $time($range['endMs']);
echo $OUTPUT->header();
echo $OUTPUT->heading($heading);
if ($canedit || $canapprove || $canrelease) {
    echo html_writer::tag('p', html_writer::link(new moodle_url($url, ['download' => 1]),
        get_string('transcriptdownload', 'local_rayeshcore'), ['class' => 'btn btn-outline-primary']));
}
echo html_writer::tag('p', html_writer::link(new moodle_url('/local/rayeshcore/jobs.php', ['id' => $courseid]),
    get_string('processingjobs', 'local_rayeshcore')));
if ($error) {
    echo html_writer::tag('p', s(get_string($error, 'local_rayeshcore')),
        ['class' => 'alert alert-danger', 'role' => 'alert', 'tabindex' => '-1', 'autofocus' => 'autofocus']);
}
if ($status) {
    echo html_writer::tag('p', s(get_string($status, 'local_rayeshcore')), ['class' => 'alert alert-success', 'role' => 'status']);
}
$revisionlinks = [];
foreach ($history as $previous) {
    $revisionlinks[] = html_writer::link(new moodle_url($url, ['revision' => $previous->id]),
        s(get_string('quizrevisionnumber', 'local_rayeshcore', $previous->revisionno)),
        (int) $previous->id === $revisionid ? ['aria-current' => 'page'] : []);
}
echo html_writer::tag('nav', html_writer::alist($revisionlinks), ['aria-label' => get_string('transcripthistory', 'local_rayeshcore')]);
$audio = new moodle_url('/local/rayeshcore/transcript_audio.php', $params);
echo html_writer::tag('audio', html_writer::link($audio, get_string('transcriptaudio', 'local_rayeshcore')), [
    'id' => 'rayesh-transcript-audio', 'src' => $audio->out(false), 'controls' => 'controls', 'preload' => 'metadata',
    'class' => 'w-100', 'aria-label' => get_string('transcriptaudio', 'local_rayeshcore'),
]);
echo html_writer::tag('p', s(get_string('transcriptrange', 'local_rayeshcore', $interval($draft['requestedRange']))), ['dir' => 'auto']);
$editable = $canedit && $latest;
$settings = ['en' => 'English', 'fa' => 'فارسی'];
foreach ($draft['segments'] as $segment) {
    $settings[$segment['language']] ??= $segment['language'];
}
if ($editable) {
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out_omit_querystring()]);
    foreach ($params + ['sesskey' => sesskey()] as $name => $value) {
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
    }
}
foreach (['segment' => $draft['segments'], 'gap' => $draft['coverage']['missingRanges']] as $type => $ranges) {
    if (!$ranges) {
        continue;
    }
    $isgap = $type === 'gap';
    echo $OUTPUT->heading(get_string($isgap ? 'transcriptmissing' : 'transcriptsegments', 'local_rayeshcore'), 3);
    echo html_writer::start_tag('ol');
    foreach ($ranges as $index => $range) {
        $id = $type . $index;
        $timestamp = $interval($range);
        echo html_writer::start_tag('li', ['class' => 'mb-3']);
        echo html_writer::tag('bdi', s($timestamp), ['dir' => 'ltr']) . ' ';
        echo html_writer::tag('button', s(get_string('transcriptseek', 'local_rayeshcore', $time($range['startMs']))), [
            'type' => 'button', 'data-transcript-time' => $range['startMs'], 'class' => 'btn btn-secondary btn-sm', 'disabled' => 'disabled',
        ]);
        if (isset($range['confidence'])) {
            echo html_writer::tag('p', s(get_string('transcriptconfidence', 'local_rayeshcore', round($range['confidence'] * 100))));
        }
        if (isset($range['speaker'])) {
            echo html_writer::tag('p', s(get_string('transcriptspeaker', 'local_rayeshcore', $range['speaker'])), ['dir' => 'auto']);
        }
        if ($editable || ($canedit && $fields)) {
            $text = $fields[$id . 'text'] ?? $range['text'] ?? '';
            $defaultlanguage = $range['language'] ?? (current_language() === 'fa' ? 'fa' : 'en');
            $language = $fields[$id . 'language'] ?? $defaultlanguage;
            if (!isset($settings[$language])) {
                $language = $defaultlanguage;
            }
            echo html_writer::div(html_writer::label(get_string($isgap ? 'transcriptgaptext' : 'transcriptsegmenttext',
                'local_rayeshcore', $timestamp), $id . 'text'));
            echo html_writer::tag('textarea', s($text), ['id' => $id . 'text', 'name' => 'fields[' . $id . 'text]',
                'class' => 'form-control', 'rows' => 3, 'maxlength' => 4000, 'lang' => $language, 'dir' => 'auto']
                + ($editable && !$isgap ? ['required' => 'required'] : []) + (!$editable ? ['readonly' => 'readonly'] : []));
            if ($editable) {
                echo html_writer::label(get_string('transcriptsegmentlanguage', 'local_rayeshcore', $timestamp), $id . 'language');
                echo html_writer::select($settings, 'fields[' . $id . 'language]', $language, false,
                    ['id' => $id . 'language', 'class' => 'form-select', 'data-transcript-language-for' => $id . 'text']);
            }
        } else if (!$isgap) {
            echo html_writer::div(html_writer::tag('span', s($range['text']), ['lang' => $range['language'], 'dir' => 'auto']));
        }
        echo html_writer::end_tag('li');
    }
    echo html_writer::end_tag('ol');
}
if ($editable) {
    echo html_writer::tag('button', s(get_string('draftedit_save', 'local_rayeshcore')),
        ['class' => 'btn btn-primary', 'type' => 'submit', 'name' => 'action', 'value' => 'save']);
    echo html_writer::end_tag('form');
}
if ($approval) {
    if ($status !== 'transcriptapproved') {
        echo html_writer::tag('p', s(get_string('transcriptapproved', 'local_rayeshcore')));
    }
    if ($canrelease && !empty($draft['localmedia'])) {
        echo $OUTPUT->single_button(new moodle_url($url, ['action' => 'index']),
            get_string('transcriptindexonly', 'local_rayeshcore'), 'post');
    }
    if ($canrelease && is_file(__DIR__ . '/publish_transcript.php')) {
        echo html_writer::link(new moodle_url('/local/rayeshcore/publish_transcript.php', $params),
            get_string('transcriptpublish', 'local_rayeshcore'), ['class' => 'btn btn-primary']);
    }
} else if ($latest && $canapprove) {
    if ((int) $revision->revisionno < 2) {
        echo html_writer::tag('p', s(get_string('transcriptneedsreview', 'local_rayeshcore')));
    } else {
        echo $OUTPUT->single_button(new moodle_url($url, ['action' => 'approve', 'hash' => $revision->contenthash]),
            get_string('transcriptapprove', 'local_rayeshcore'), 'post');
    }
}
echo $OUTPUT->footer();
