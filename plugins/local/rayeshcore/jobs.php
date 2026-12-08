<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\artifact_registry;
use local_rayeshcore\course_jobs;
use local_rayeshcore\source_registry;
use local_rayeshcore\studio_access;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('id', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
$context = studio_access::require_course($courseid);
require_capability('local/rayeshcore:manageartifacts', $context);

$packageid = optional_param('package', 0, PARAM_INT);
$queuedid = optional_param('queued', 0, PARAM_INT);
$cancelid = optional_param('cancelling', 0, PARAM_INT);
$package = $packageid > 0 ? artifact_registry::get_package($courseid, $packageid) : null;
$url = new moodle_url('/local/rayeshcore/jobs.php', ['id' => $courseid] + ($package ? ['package' => $packageid] : []));
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('processingjobs', 'local_rayeshcore'));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

$questiontypes = $package ? course_jobs::available_question_types() : [];
$selection = [
    'title' => '',
    'language' => current_language() === 'fa' ? 'fa' : 'en',
    'count' => 1,
    'types' => array_slice($questiontypes, 0, 1),
];
$selectedsource = optional_param('source', 0, PARAM_INT);
$submission = bin2hex(random_bytes(24));
$formerror = null;
if (data_submitted()) {
    require_sesskey();
    $cancel = optional_param('cancel', 0, PARAM_INT);
    if ($cancel > 0) {
        course_jobs::request_cancellation($courseid, $cancel);
        redirect(new moodle_url($url, ['cancelling' => $cancel]));
    }
    if (!$package) {
        throw new moodle_exception('processinginvalid', 'local_rayeshcore');
    }
    $selectedsource = optional_param('source', 0, PARAM_INT);
    $submittedkey = optional_param('submission', '', PARAM_ALPHANUM);
    $selection = [
        'title' => optional_param('title', '', PARAM_TEXT),
        'language' => optional_param('language', '', PARAM_ALPHA),
        'count' => optional_param('count', 0, PARAM_INT),
        'types' => optional_param_array('types', [], PARAM_ALPHA),
    ];
    try {
        $jobid = course_jobs::enqueue($courseid, $selectedsource, $submittedkey, $packageid, $selection);
        redirect(new moodle_url($url, ['queued' => $jobid]));
    } catch (moodle_exception $exception) {
        if (!in_array($exception->errorcode, ['processinginvalid', 'processingtypecount', 'processingunsupportedtype',
                'processingconflict', 'processingquota', 'sourceunavailable', 'sourcechanged', 'sourcewithdrawn'], true)) {
            throw $exception;
        }
        $formerror = $exception->errorcode;
        if (preg_match('/\A[0-9a-f]{48}\z/', $submittedkey)) {
            $submission = $submittedkey;
        }
    }
}

$sources = [];
foreach (source_registry::list_resources($courseid) as $resource) {
    if ($resource['revisionid'] !== null && $resource['mimetype'] === 'text/plain'
            && $resource['filesize'] > 0 && $resource['filesize'] <= course_jobs::MAX_TEXT_BYTES) {
        $sources[$resource['revisionid']] = s($resource['filename']);
    }
}
$owned = course_jobs::list_owned($courseid, $package ? $packageid : null);
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('processingjobs', 'local_rayeshcore'));
if (!data_submitted() && $selectedsource && !isset($sources[$selectedsource])) {
    echo $OUTPUT->notification(get_string('sourceunavailable', 'local_rayeshcore'), \core\output\notification::NOTIFY_WARNING);
}
if ($package && get_config('local_rayeshcore', 'synthetic_media_enabled')) {
    echo html_writer::tag('p', html_writer::link(
        new moodle_url('/local/rayeshcore/transcribe.php', ['id' => $courseid, 'package' => $packageid]),
        get_string('mediatranscribe', 'local_rayeshcore'),
    ));
}
if (isset($owned[$queuedid])) {
    echo html_writer::tag('p', s(get_string('processingqueued', 'local_rayeshcore')),
        ['class' => 'alert alert-success', 'role' => 'status']);
}
if (isset($owned[$cancelid])) {
    echo html_writer::tag('p', s(get_string('processingcancellationqueued', 'local_rayeshcore')),
        ['class' => 'alert alert-info', 'role' => 'status']);
}
if ($formerror) {
    echo html_writer::tag('p', s(get_string($formerror, 'local_rayeshcore')), [
        'class' => 'alert alert-danger', 'id' => 'quizdraft-error', 'role' => 'alert', 'tabindex' => '-1', 'autofocus' => 'autofocus',
    ]);
}
if ($sources && $package && $questiontypes) {
    echo $OUTPUT->heading(format_string($package->name, true, ['context' => $context]), 3);
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out_omit_querystring()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => $courseid]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'package', 'value' => $packageid]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'submission', 'value' => $submission]);
    echo html_writer::label(get_string('processingsource', 'local_rayeshcore'), 'menu-source');
    echo html_writer::select($sources, 'source', $selectedsource,
        $selectedsource && !isset($sources[$selectedsource]) ? get_string('choose') : false,
        ['id' => 'menu-source', 'class' => 'form-select', 'required' => 'required']);
    echo html_writer::label(get_string('quizdrafttitle', 'local_rayeshcore'), 'quizdraft-title');
    echo html_writer::empty_tag('input', ['id' => 'quizdraft-title', 'name' => 'title', 'type' => 'text',
        'class' => 'form-control', 'required' => 'required', 'maxlength' => 255, 'value' => $selection['title']]);
    echo html_writer::label(get_string('quizdraftlanguage', 'local_rayeshcore'), 'quizdraft-language');
    echo html_writer::select(['en' => 'English', 'fa' => 'فارسی'], 'language', $selection['language'], false,
        ['id' => 'quizdraft-language', 'class' => 'form-select']);
    echo html_writer::label(get_string('quizdraftcount', 'local_rayeshcore'), 'quizdraft-count');
    echo html_writer::empty_tag('input', ['id' => 'quizdraft-count', 'name' => 'count', 'type' => 'number',
        'class' => 'form-control', 'value' => $selection['count'], 'min' => 1, 'max' => 20, 'required' => 'required']);
    $typeerror = in_array($formerror, ['processingtypecount', 'processingunsupportedtype'], true);
    echo html_writer::start_tag('fieldset', $typeerror ? ['aria-describedby' => 'quizdraft-error', 'aria-invalid' => 'true'] : []);
    echo html_writer::tag('legend', get_string('quizdrafttypes', 'local_rayeshcore'));
    foreach ($questiontypes as $type) {
        echo html_writer::checkbox('types[]', $type, in_array($type, $selection['types'], true),
            s(get_string('pluginname', 'qtype_' . $type)), ['id' => 'quizdraft-' . $type]);
    }
    echo html_writer::end_tag('fieldset');
    echo html_writer::tag('button', get_string('quizdraftsubmit', 'local_rayeshcore'), ['type' => 'submit', 'class' => 'btn btn-primary']);
    echo html_writer::end_tag('form');
} else if ($package && !$questiontypes) {
    echo $OUTPUT->notification(get_string('quizdraftnotypes', 'local_rayeshcore'), \core\output\notification::NOTIFY_INFO);
} else if ($package) {
    echo html_writer::tag('p', html_writer::link(
        new moodle_url('/local/rayeshcore/studio.php', ['id' => $courseid]),
        get_string('studiosourcedraftempty', 'local_rayeshcore'),
    ));
}
if ($owned) {
    $items = [];
    foreach ($owned as $job) {
        $state = $job->revisionid && $job->state === 'succeeded' ? 'draft' : $job->state;
        $item = s(get_string('processingjobstatus', 'local_rayeshcore', (object) [
            'id' => $job->id, 'state' => get_string('job_' . $state, 'local_rayeshcore'),
        ]));
        if (course_jobs::cancellable($job->state)) {
            $item .= $OUTPUT->single_button(
                new moodle_url($url, ['cancel' => $job->id]),
                get_string('cancel'),
                'post',
            );
        }
        if ($job->revisionid) {
            $ismedia = $job->workload === 'media';
            $item .= ' ' . html_writer::link(
                new moodle_url($ismedia ? '/local/rayeshcore/transcript.php' : '/local/rayeshcore/review.php',
                    ['id' => $courseid, 'revision' => $job->revisionid]),
                get_string($ismedia ? 'transcriptview' : 'quizdraftreview', 'local_rayeshcore'),
            );
        }
        $items[] = $item;
    }
    echo html_writer::alist($items);
} else {
    echo $OUTPUT->notification(get_string('processingempty', 'local_rayeshcore'), \core\output\notification::NOTIFY_INFO);
}
echo $OUTPUT->footer();
