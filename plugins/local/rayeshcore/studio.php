<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\course_jobs;
use local_rayeshcore\form\register_source;
use local_rayeshcore\media_source;
use local_rayeshcore\restore_links;
use local_rayeshcore\source_registry;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('id', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
$context = context_course::instance($courseid);

// Keep old bookmarks and quiz redirects usable without reopening Studio.
if (get_config('local_rayeshcore', 'moodleplusonly')) {
    if (\local_aiquizgen\moodle_plus_access::is_enabled_for($courseid)) {
        $page = \local_aiquizgen\moodle_plus_access::is_operator($context) ? 'moodleplus' : 'guide';
        redirect(new moodle_url("/local/aiquizgen/{$page}.php", ['id' => $courseid]));
    }
    $message = right_to_left()
        ? 'مودل پلاس برای این درس فعال نیست. از فهرست درس‌ها، درسی را انتخاب کنید که زبانهٔ مودل پلاس دارد.'
        : 'Moodle Plus is unavailable for this course. Choose a course with a Moodle Plus tab.';
    \core\notification::info($message);
    redirect(new moodle_url('/course/view.php', ['id' => $courseid]));
}

require_capability('local/rayeshcore:usestudio', $context);

$url = new moodle_url('/local/rayeshcore/studio.php', ['id' => $courseid]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('pluginname', 'local_rayeshcore'));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

$resources = source_registry::list_resources($courseid);
$sourceid = optional_param('source', 0, PARAM_INT);
$current = null;
$options = [];
$selection = [];
foreach ($resources as $resource) {
    $key = $resource['cmid'] . ':' . $resource['fileid'];
    $selection[$key] = $resource;
    if ($sourceid && $sourceid === $resource['revisionid']) {
        $current = $resource;
    }
    $filename = $resource['filename'];
    if (\core_text::strlen($filename) > 40) {
        $filename = \core_text::substr($filename, 0, 20) . '…' . \core_text::substr($filename, -16);
    }
    $options[$key] = get_string('sourceoption', 'local_rayeshcore', (object) [
        'name' => format_string($resource['name'], true, ['context' => $context]),
        'filename' => s($filename),
        'state' => get_string('source_' . $resource['state'], 'local_rayeshcore'),
    ]);
}

$form = null;
if ($options) {
    $form = new register_source($url, ['options' => $options, 'courseid' => $courseid]);
    $form->set_data(['source' => $current ? $current['cmid'] . ':' . $current['fileid'] : '']);
}
$sourceerror = null;
if (data_submitted()) {
    require_sesskey();
    $data = $form?->get_data();
    $resource = $data ? ($selection[$data->source] ?? null) : null;
    if ($resource) {
        try {
            $revision = source_registry::register($courseid, $resource['cmid'], $resource['fileid']);
            $next = new moodle_url($url, ['source' => $revision->id]);
            $next->set_anchor('rayesh-selected-source');
            redirect($next);
        } catch (moodle_exception $exception) {
            if (!in_array($exception->errorcode, ['sourceunavailable', 'sourcechanged', 'sourcewithdrawn', 'sourcebusy'], true)) {
                throw $exception;
            }
            $sourceerror = $exception->errorcode;
        }
    } else {
        $sourceerror = 'sourceunavailable';
    }
}

$manage = has_capability('local/rayeshcore:manageartifacts', $context);
$release = has_capability('local/rayeshcore:release', $context);
$link = static fn(string $path, string $label): array => [
    'url' => (new moodle_url('/local/rayeshcore/' . $path . '.php', ['id' => $courseid]))->out(false),
    'label' => get_string($label, 'local_rayeshcore'),
];
$tools = [$link('history', 'legacyhistory')];
if (restore_links::list_for_course($courseid)) {
    $tools[] = $link('restored', 'restoredlinks');
}
if ($manage) {
    $tools[] = $link('jobs', 'processingjobs');
    $tools[] = $link('packages', 'packageworkspace_title');
}
if (has_any_capability(['local/rayeshcore:manageartifacts', 'local/rayeshcore:approve', 'local/rayeshcore:release'], $context)) {
    $tools[] = $link('library', 'studiolibrary');
}
if (has_capability('local/rayeshcore:withdrawsources', $context)) {
    $tools[] = $link('sources', 'sourcelifecycleheading');
}
$assistantlinks = $release ? [$link('knowledge', 'studioknowledgeaction')] : [];
if (has_all_capabilities(['moodle/course:manageactivities', 'mod/rayeshassistant:addinstance', 'mod/rayeshassistant:configure'],
        $context) && course_allowed_module($course, 'rayeshassistant')) {
    $assistantlinks[] = [
        'url' => (new moodle_url('/course/modedit.php', ['add' => 'rayeshassistant', 'course' => $courseid,
            'section' => 0, 'return' => 0]))->out(false),
        'label' => get_string('studioaddassistant', 'local_rayeshcore'),
    ];
}
$selected = null;
if ($current) {
    $mime = $current['mimetype'];
    $isvideo = str_starts_with($mime, 'video/');
    $ismedia = \local_rayeshcore\source_preparation::is_media($mime, $current['filename']);
    $isdocument = \local_rayeshcore\source_preparation::is_document($mime, $current['filename']);
    $workerinput = $ismedia || \local_rayeshcore\source_preparation::uses_ocr($current['filename']);
    $workdir = \local_rayeshcore\source_preparation::directory($courseid, $sourceid);
    $prepared = $workerinput && is_file("$workdir/result.json");
    $pending = $workerinput && !$prepared && is_file("$workdir/request.json") && !is_file("$workdir/error.json");
    $istext = $mime === 'text/plain' && $current['filesize'] > 0 && $current['filesize'] <= course_jobs::MAX_TEXT_BYTES;
    $isaudio = $mime === 'audio/wav' && $current['filesize'] <= media_source::MAX_BYTES;
    $processing = get_config('local_rayeshcore', 'processing_endpoint') && get_config('local_rayeshcore', 'processing_secret');
    $mediaenabled = get_config('local_rayeshcore', 'synthetic_media_enabled');
    $approved = $isaudio && course_jobs::is_approved_recording($current['fingerprint']);
    $ready = $manage && $processing && ($istext || ($mediaenabled && $approved));
    $nextstep = match (true) {
        !$manage => 'studionextpermission',
        $prepared => 'studiopreparedhelp',
        $pending => 'studioprocessinghelp',
        $ismedia => 'studiochoosetranscription',
        $isdocument => 'studiodocumenthelp',
        default => 'unreadableformat',
    };
    $selected = [
        'name' => html_to_text(format_string($current['name'], true, ['context' => $context])),
        'filename' => $current['filename'],
        'resourcelink' => (new moodle_url('/mod/resource/view.php', ['id' => $current['cmid']]))->out(false),
        'isvideo' => $isvideo,
        'prepareurl' => $manage && ($ismedia || $isdocument) ? (new moodle_url('/local/rayeshcore/prepare.php',
            ['id' => $courseid, 'source' => $sourceid]))->out(false) : null,
        'startpreparation' => $workerinput && !$prepared && !$pending,
        'courseid' => $courseid, 'sourceid' => $sourceid, 'sesskey' => sesskey(),
        'preparelabel' => get_string(match (true) {
            $prepared => 'openprepared', $pending => 'viewpreparation', $ismedia => 'transcribefile', default => 'preparefile',
        }, 'local_rayeshcore'),
        'nextstep' => get_string($nextstep, 'local_rayeshcore'),
        'nexturl' => $ready ? (new moodle_url('/local/rayeshcore/packages.php',
            ['id' => $courseid, 'source' => $sourceid, 'task' => $istext ? 'quiz' : 'transcribe']))->out(false) : null,
    ];
    if (in_array($mime, ['video/mp4', 'video/webm'], true)) {
        $file = get_file_storage()->get_file_by_id($current['fileid']);
        if ($file) {
            $cm = get_fast_modinfo($course)->get_cm($current['cmid']);
            $revision = $DB->get_field('resource', 'revision', ['id' => $cm->instance], MUST_EXIST);
            $selected['videourl'] = moodle_url::make_pluginfile_url($file->get_contextid(), 'mod_resource', 'content',
                $revision, $file->get_filepath(), $file->get_filename())->out(false);
        }
    }
}
echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_rayeshcore/studio', [
    'sourceform' => $form?->render(),
    'addfileurl' => has_all_capabilities(['moodle/course:manageactivities', 'mod/resource:addinstance'], $context)
        && course_allowed_module($course, 'resource') ? (new moodle_url('/course/modedit.php',
            ['add' => 'resource', 'course' => $courseid, 'section' => 0, 'return' => 0]))->out(false) : null,
    'sourceerror' => $sourceerror ? get_string($sourceerror, 'local_rayeshcore') : null,
    'missingselection' => $sourceid && !$current,
    'selected' => $selected,
    'hasassistantlinks' => (bool) $assistantlinks,
    'assistantlinks' => $assistantlinks,
    'tools' => $tools,
]);
echo $OUTPUT->footer();
