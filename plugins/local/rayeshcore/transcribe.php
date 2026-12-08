<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\artifact_registry;
use local_rayeshcore\course_jobs;
use local_rayeshcore\media_source;
use local_rayeshcore\source_registry;
use local_rayeshcore\studio_access;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('id', PARAM_INT);
$packageid = required_param('package', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
$context = studio_access::require_course($courseid);
require_capability('local/rayeshcore:manageartifacts', $context);
course_jobs::require_media_enabled();
artifact_registry::get_package($courseid, $packageid);
$params = ['id' => $courseid, 'package' => $packageid];
$url = new moodle_url('/local/rayeshcore/transcribe.php', $params);
$jobsurl = new moodle_url('/local/rayeshcore/jobs.php', $params);
$heading = get_string('mediatranscribe', 'local_rayeshcore');
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title($heading);
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

$selection = ['source' => optional_param('source', 0, PARAM_INT), 'title' => '',
    'language' => current_language() === 'fa' ? 'fa' : 'en', 'start' => 0, 'end' => 0];
$submission = bin2hex(random_bytes(24));
$error = null;
if (data_submitted()) {
    require_sesskey();
    $selection = [
        'source' => required_param('source', PARAM_INT), 'title' => required_param('title', PARAM_TEXT),
        'language' => required_param('language', PARAM_ALPHA), 'start' => required_param('start', PARAM_INT),
        'end' => required_param('end', PARAM_INT),
    ];
    $key = required_param('submission', PARAM_ALPHANUM);
    try {
        $job = course_jobs::enqueue_media($courseid, $selection['source'], $key, $packageid, $selection['title'],
            $selection['language'], $selection['start'], $selection['end']);
        redirect(new moodle_url($jobsurl, ['queued' => $job]));
    } catch (moodle_exception $exception) {
        if (!in_array($exception->errorcode, ['processinginvalid', 'processingconflict', 'processingquota',
                'sourceunavailable', 'sourcechanged', 'sourcewithdrawn', 'mediaunsupported', 'mediaunapproved'], true)) {
            throw $exception;
        }
        $error = $exception->errorcode;
        if (preg_match('/\A[0-9a-f]{48}\z/', $key)) {
            $submission = $key;
        }
    }
}

$sources = [];
foreach (source_registry::list_resources($courseid) as $resource) {
    if ($resource['revisionid'] && $resource['mimetype'] === 'audio/wav' && $resource['filesize'] <= media_source::MAX_BYTES
            && course_jobs::is_approved_recording($resource['fingerprint'])) {
        $sources[$resource['revisionid']] = s($resource['filename']);
    }
}
echo $OUTPUT->header();
echo $OUTPUT->heading($heading);
if (!data_submitted() && $selection['source'] && !isset($sources[$selection['source']])) {
    echo $OUTPUT->notification(get_string('sourceunavailable', 'local_rayeshcore'), \core\output\notification::NOTIFY_WARNING);
}
echo html_writer::tag('p', html_writer::link($jobsurl, get_string('processingjobs', 'local_rayeshcore')));
if ($error) {
    echo html_writer::tag('p', s(get_string($error, 'local_rayeshcore')),
        ['class' => 'alert alert-danger', 'role' => 'alert', 'tabindex' => '-1', 'autofocus' => 'autofocus']);
}
echo html_writer::tag('p', s(get_string('mediaunsupported', 'local_rayeshcore')));
if (!$sources) {
    echo html_writer::tag('p', html_writer::link(new moodle_url('/local/rayeshcore/studio.php', ['id' => $courseid]),
        get_string('medianoregistered', 'local_rayeshcore')));
} else {
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out_omit_querystring()]);
    foreach ($params + ['sesskey' => sesskey(), 'submission' => $submission] as $name => $value) {
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
    }
    $fields = ['source' => 'studioapprovedrecording', 'title' => 'mediatitle', 'language' => 'quizdraftlanguage',
        'start' => 'mediastart', 'end' => 'mediaend'];
    foreach ($fields as $name => $label) {
        $id = 'rayesh-media-' . $name;
        echo html_writer::start_div('mb-3');
        echo html_writer::label(get_string($label, 'local_rayeshcore'), $id);
        $options = match ($name) { 'source' => $sources, 'language' => ['en' => 'English', 'fa' => 'فارسی'], default => null };
        if ($options !== null) {
            $choose = $name === 'source' && $selection[$name] && !isset($options[$selection[$name]]) ? get_string('choose') : false;
            echo html_writer::select($options, $name, $selection[$name], $choose,
                ['id' => $id, 'class' => 'form-select', 'required' => 'required']);
        } else {
            $attributes = $name === 'title' ? ['type' => 'text', 'maxlength' => 255]
                : ['type' => 'number', 'min' => 0, 'max' => 60000, 'step' => 1];
            echo html_writer::empty_tag('input', $attributes + ['id' => $id, 'name' => $name, 'value' => $selection[$name],
                'class' => 'form-control', 'required' => 'required']);
        }
        echo html_writer::end_div();
    }
    echo html_writer::tag('button', s($heading), ['type' => 'submit', 'class' => 'btn btn-primary']);
    echo html_writer::end_tag('form');
}
echo $OUTPUT->footer();
