<?php
use local_rayeshcore\artifact_registry;
use local_rayeshcore\document_evidence;
use local_rayeshcore\source_preparation;
use local_rayeshcore\source_registry;
use local_rayeshcore\studio_access;
use local_rayeshcore\transcript_candidate;

require_once(__DIR__ . '/../../config.php');
$courseid = required_param('id', PARAM_INT);
$sourceid = required_param('source', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
$context = studio_access::require_course($courseid);
require_capability('local/rayeshcore:manageartifacts', $context);
$file = source_registry::resolve($courseid, $sourceid);
$media = source_preparation::is_media($file->get_mimetype(), $file->get_filename());
$pdf = source_preparation::uses_ocr($file->get_filename());
$queued = $media || $pdf;
if (!$media && !source_preparation::is_document($file->get_mimetype(), $file->get_filename())) {
    throw new moodle_exception('unreadableformat', 'local_rayeshcore');
}
$url = new moodle_url('/local/rayeshcore/prepare.php', ['id' => $courseid, 'source' => $sourceid]);
$PAGE->set_url($url);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('preparefile', 'local_rayeshcore'));
$PAGE->set_heading(format_string($course->fullname));
$directory = source_preparation::directory($courseid, $sourceid);
$result = $queued ? source_preparation::result($courseid, $sourceid) : null;
$segments = $result && $media ? $result['segments'] : [];
$parts = transcript_candidate::review_parts($segments);
$visualsegments = $result['visualSegments'] ?? [];
$canreleasevisuals = $visualsegments && has_all_capabilities(
    ['local/rayeshcore:approve', 'local/rayeshcore:release'], $context);
$text = $queued ? implode("\n", array_column($result[$pdf ? 'pages' : 'segments'] ?? [], 'text'))
    : \local_aiquizgen\text_extractor::extract_text($file, PHP_INT_MAX);
$canreleasedocument = !$media && trim($text) !== '' && has_all_capabilities(
    ['local/rayeshcore:approve', 'local/rayeshcore:release'], $context);
$excerpts = $canreleasedocument ? document_evidence::segments(
    $pdf ? $result['pages'] : [['page' => 0, 'text' => $text]]) : [];
$extractorprofile = $result['extractorProfile'] ?? null;
$excerptshash = hash('sha256', json_encode($excerpts, JSON_THROW_ON_ERROR));
$reviewhash = document_evidence::review_hash($excerptshash, $extractorprofile);
if (data_submitted()) {
    require_sesskey();
    $action = required_param('action', PARAM_ALPHA);
    if ($action === 'approvevisuals' && $canreleasevisuals) {
        $publication = \local_rayeshcore\document_evidence::release($courseid, $sourceid, $visualsegments,
            required_param('hash', PARAM_ALPHANUM));
        \local_rayeshcore\course_knowledge::index($courseid, $publication);
        redirect(new moodle_url('/local/rayeshcore/knowledge.php', ['id' => $courseid]));
    }
    if ($action === 'preparevisuals' && source_preparation::is_video($file) && $result
            && empty($result['visualExtraction'])) {
        source_preparation::queue($courseid, $sourceid, $file, true);
        redirect($url);
    }
    if ($action === 'approve' && $canreleasedocument) {
        if (!hash_equals($reviewhash, required_param('hash', PARAM_ALPHANUM))) {
            throw new moodle_exception('sourcechanged', 'local_rayeshcore');
        }
        $publication = document_evidence::release($courseid, $sourceid, $excerpts, $excerptshash, $extractorprofile);
        \local_rayeshcore\course_knowledge::index($courseid, $publication);
        redirect(new moodle_url('/local/rayeshcore/knowledge.php', ['id' => $courseid]),
            get_string('documentready', 'local_rayeshcore'));
    }
    if ($queued && $action === 'transcribe' && \local_aiquizgen\ai_service::avalai_configured()) {
        source_preparation::queue($courseid, $sourceid, $file);
        redirect($url);
    }
    if ($queued && $action === 'transcribe') {
        redirect($url);
    }
    if ($action !== 'review' || !$segments) {
        throw new moodle_exception('processinginvalid', 'local_rayeshcore');
    }
    $partnumber = optional_param('part', 0, PARAM_INT);
    if (!isset($parts[$partnumber])) {
        throw new moodle_exception('processinginvalid', 'local_rayeshcore');
    }
    $segments = $parts[$partnumber];
    $partkey = count($parts) === 1 ? 'full' : 'part-' . $partnumber;
    $lock = \core\lock\lock_config::get_lock_factory('local_rayeshcore_sources')->get_lock("import:$sourceid:$partkey", 10);
    if (!$lock) {
        throw new moodle_exception('sourcebusy', 'local_rayeshcore');
    }
    try {
        $marker = "$directory/review-$partkey";
        $revisionid = is_file($marker) ? (int) file_get_contents($marker) : 0;
        if (!$revisionid || !$DB->record_exists('local_rayeshcore_artifact_revs', ['id' => $revisionid])) {
            $range = ['startMs' => $partnumber === 0 ? 0 : $segments[0]['startMs'],
                'endMs' => $partnumber === count($parts) - 1 ? $result['durationMs']
                    : $parts[$partnumber + 1][0]['startMs']];
            $fingerprint = $DB->get_field('local_rayeshcore_source_revs', 'fingerprint', ['id' => $sourceid], MUST_EXIST);
            $candidate = transcript_candidate::revise_segments(['kind' => 'transcript_candidate', 'localmedia' => true,
                'sourceRevisionId' => $sourceid, 'fingerprint' => $fingerprint, 'durationMs' => $result['durationMs'],
                'requestedRange' => $range], $segments);
            $transaction = $DB->start_delegated_transaction();
            $title = core_text::substr(pathinfo($file->get_filename(), PATHINFO_FILENAME), 0, 195);
            if (count($parts) > 1) {
                $title .= ' · ' . ($partnumber + 1) . '/' . count($parts);
            }
            $package = artifact_registry::create_package($courseid, $title);
            $artifact = artifact_registry::create_artifact($courseid, $package->id, 'transcript', $title);
            $revisionid = artifact_registry::add_revision($courseid, $artifact->id, $candidate, [$sourceid])->id;
            $transaction->allow_commit();
            file_put_contents($marker, (string) $revisionid);
        }
    } finally {
        $lock->release();
    }
    $revision = artifact_registry::get_revision($courseid, $revisionid);
    $latest = $DB->get_records('local_rayeshcore_artifact_revs', ['artifactid' => $revision->artifactid],
        'revisionno DESC', 'id', 0, 1);
    $revisionid = (int) array_key_first($latest);
    redirect(new moodle_url('/local/rayeshcore/transcript.php', ['id' => $courseid, 'revision' => $revisionid]));
}
echo $OUTPUT->header();
echo html_writer::start_div('rayesh-studio card card-body my-3');
echo $OUTPUT->heading(s($file->get_filename()), 2, 'h4 text-break');
echo html_writer::link(new moodle_url('/local/rayeshcore/studio.php', $url->params()), get_string('pluginname', 'local_rayeshcore'));
if ($queued && !$result && !\local_aiquizgen\ai_service::avalai_configured()) {
    echo $OUTPUT->notification(get_string('avalaikeyneeded', 'local_rayeshcore'));
    if (has_capability('moodle/site:config', context_system::instance())) {
        echo html_writer::link(new moodle_url('/admin/settings.php', ['section' => 'local_aiquizgen']),
            get_string('settings'));
    }
} else if ($queued && !$result) {
    $failed = is_file("$directory/error.json");
    $heartbeat = make_temp_directory('rayesh-avalai-preparation') . '/heartbeat';
    if (!is_file($heartbeat) || filemtime($heartbeat) < time() - 90) {
        echo $OUTPUT->notification(get_string('prepareworkeroffline', 'local_rayeshcore'));
    }
    if ($failed || !is_file("$directory/request.json")) {
        if ($failed) {
            $failure = json_decode(file_get_contents("$directory/error.json"), true);
            $message = match ($failure['code'] ?? '') {
                'provider_unreachable', 'provider_unavailable', 'provider_throttled' => 'preparationproviderfailed',
                'provider_unconfigured', 'provider_unauthorized' => 'avalaikeyneeded',
                'configuration_unavailable' => 'preparationconfigfailed',
                'document_no_text', 'media_no_speech', 'media_no_evidence' => 'preparationfailed',
                default => 'preparationprocessingfailed',
            };
            echo $OUTPUT->notification(get_string($message, 'local_rayeshcore'));
        }
        echo $OUTPUT->single_button(new moodle_url($url, ['action' => 'transcribe']),
            get_string($pdf ? 'preparefile' : 'transcribefile', 'local_rayeshcore'), 'post');
    } else {
        $progress = is_file("$directory/progress.json") ? (int) file_get_contents("$directory/progress.json") : 0;
        echo html_writer::tag('p', ($media ? get_string('avalaiseconds', 'local_rayeshcore',
            is_file("$directory/processed-ms.json") ? intdiv((int) file_get_contents("$directory/processed-ms.json"), 1000) : 0)
            : get_string('preparingpercent', 'local_rayeshcore', $progress)), ['role' => 'status']);
        echo html_writer::link($url, get_string('refresh'));
        $PAGE->requires->js_amd_inline("setTimeout(function() { window.location.reload(); }, 15000);");
    }
} else if (trim($text) === '') {
    echo $OUTPUT->notification(get_string('preparationfailed', 'local_rayeshcore'));
} else {
    if (strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION)) === 'pdf' && empty($result['extractorProfile'])) {
        echo $OUTPUT->single_button(new moodle_url($url, ['action' => 'transcribe']),
            get_string('prepareupdatedpdf', 'local_rayeshcore'), 'post');
    }
    if (source_preparation::is_video($file) && empty($result['visualExtraction'])) {
        echo $OUTPUT->single_button(new moodle_url($url, ['action' => 'preparevisuals']),
            get_string('preparevisuals', 'local_rayeshcore'), 'post');
    }
    if (!empty($result['visualExtraction'])) {
        echo html_writer::tag('p', s(get_string('visualcoverage', 'local_rayeshcore')));
    }
    foreach ($visualsegments as $visual) {
        echo html_writer::tag('p', s(gmdate('H:i:s', intdiv($visual['startMs'], 1000)))
            . ' ' . nl2br(s($visual['text'])), ['dir' => 'auto']);
    }
    if ($canreleasevisuals) {
        echo $OUTPUT->single_button(new moodle_url($url, ['action' => 'approvevisuals',
            'hash' => hash('sha256', json_encode($visualsegments, JSON_THROW_ON_ERROR))]),
            get_string('approvevisuals', 'local_rayeshcore'), 'post');
    }
    $unreadablepages = $result['coverage']['unreadablePages'] ?? [];
    if ($unreadablepages) {
        echo $OUTPUT->notification(get_string('preparationmissingpages', 'local_rayeshcore', implode(', ', $unreadablepages)));
    }
    if (has_capability('local/aiquizgen:generate', $context) && \local_aiquizgen\legacy_workflow::available()) {
        echo html_writer::div(html_writer::link(new moodle_url('/local/aiquizgen/view.php',
            ['id' => $courseid, 'studiofile' => $file->get_id()]), get_string('quizfromfile', 'local_rayeshcore'),
            ['class' => 'btn btn-primary']), 'my-3');
    }
    if ($segments) {
        foreach ($parts as $number => $part) {
            $label = get_string('reviewwholetranscript', 'local_rayeshcore');
            if (count($parts) > 1) {
                $label .= ' · ' . ($number + 1) . '/' . count($parts);
            }
            echo $OUTPUT->single_button(new moodle_url($url, ['action' => 'review', 'part' => $number]), $label, 'post');
        }
    }
    echo html_writer::tag('details', html_writer::tag('summary', get_string('preparedtext', 'local_rayeshcore'))
        . html_writer::div(nl2br(s($text)), 'my-2', ['dir' => 'auto']), ['class' => 'my-3', 'open' => 'open']);
    if ($excerpts) {
        echo $OUTPUT->single_button(new moodle_url($url, ['action' => 'approve',
            'hash' => $reviewhash]),
            get_string('approvedocument', 'local_rayeshcore'), 'post');
    }
}
echo html_writer::end_div();
echo $OUTPUT->footer();
