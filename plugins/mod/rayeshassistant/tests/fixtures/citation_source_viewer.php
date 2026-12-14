<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_aiquizgen\quiz_builder;
use local_rayeshcore\artifact_registry;
use local_rayeshcore\course_knowledge;
use local_rayeshcore\document_evidence;
use local_rayeshcore\release_authorization;
use local_rayeshcore\source_registry;
use local_rayeshcore\transcript_candidate;
use local_rayeshcore\transcript_editor;
use local_rayeshcore\transcript_files;
use local_rayeshcore\transcript_publication;
use mod_rayeshassistant\citation_link;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->libdir . '/resourcelib.php');
require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->dirroot . '/mod/rayeshassistant/lib.php');

$port = parse_url($CFG->wwwroot, PHP_URL_PORT);
if (!in_array($CFG->wwwroot, ['http://127.0.0.1:8093', 'http://127.0.0.1:8097'], true)
        || $SITE->shortname !== 'rayesh-p0-001' || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    throw new RuntimeException('Run this fixture only in the isolated Moodle environment.');
}

$assert = static function (bool $valid, string $message): void {
    if (!$valid) {
        throw new RuntimeException($message);
    }
};

$request = static function (CurlHandle $client, moodle_url $url, ?array $form = null, ?string $range = null): array {
    curl_setopt_array($client, [
        CURLOPT_HTTPGET => true, CURLOPT_URL => $url->out(false), CURLOPT_FOLLOWLOCATION => false, CURLOPT_RANGE => $range,
    ]);
    if ($form !== null) {
        curl_setopt_array($client, [CURLOPT_POSTFIELDS => http_build_query($form), CURLOPT_FOLLOWLOCATION => true]);
    }
    $result = curl_exec($client);
    if ($result === false) {
        throw new RuntimeException('The isolated Moodle HTTP request failed.');
    }
    $size = curl_getinfo($client, CURLINFO_HEADER_SIZE);
    return [curl_getinfo($client, CURLINFO_RESPONSE_CODE), substr($result, $size), substr($result, 0, $size)];
};

$link = static function (string $html, string $id): ?string {
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    $href = (new DOMXPath($dom))->evaluate('string(//a[@id="' . $id . '"]/@href)');
    return $href === '' ? null : $href;
};

$pdf = "%PDF-1.4\n";
$offsets = [0];
$font = '/Font << /F1 7 0 R >>';
$first = 'BT /F1 24 Tf 30 260 Td (First page) Tj ET';
$second = 'BT /F1 24 Tf 30 260 Td (Second page) Tj ET';
$objects = [
    '<< /Type /Catalog /Pages 2 0 R >>',
    '<< /Type /Pages /Kids [3 0 R 4 0 R] /Count 2 >>',
    "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] /Resources << $font >> /Contents 5 0 R >>",
    "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] /Resources << $font >> /Contents 6 0 R >>",
    '<< /Length ' . strlen($first) . " >>\nstream\n$first\nendstream",
    '<< /Length ' . strlen($second) . " >>\nstream\n$second\nendstream",
    '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
];
foreach ($objects as $index => $object) {
    $offsets[] = strlen($pdf);
    $pdf .= ($index + 1) . " 0 obj\n$object\nendobj\n";
}
$xref = strlen($pdf);
$pdf .= "xref\n0 8\n0000000000 65535 f \n";
foreach (array_slice($offsets, 1) as $offset) {
    $pdf .= sprintf("%010d 00000 n \n", $offset);
}
$pdf .= "trailer\n<< /Size 8 /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";

$admin = get_admin();
\core\session\manager::set_user($admin);
$generator = \core\test\testing_util::get_data_generator();
$course = $generator->create_course(['shortname' => 'citation-viewer-' . bin2hex(random_bytes(6))]);
$password = getenv('RAYESH_CITATION_BROWSER_PASSWORD') ?: (bin2hex(random_bytes(18)) . 'Aa9!');
$teacher = $generator->create_user();
$learner = $generator->create_user(['password' => $password]);
$outsider = $generator->create_user(['password' => $password]);
$storage = get_file_storage();
$CFG->forced_plugin_settings['tool_recyclebin']['coursebinenable'] = 0;

$createfile = static function (string $filename, string $mime, string $bytes) use (
    $generator, $storage, $course
): array {
    $resource = $generator->create_module('resource', [
        'course' => $course->id, 'defaultfilename' => $filename, 'display' => RESOURCELIB_DISPLAY_OPEN,
    ]);
    $context = context_module::instance($resource->cmid);
    $storage->get_file($context->id, 'mod_resource', 'content', 0, '/', $filename)->delete();
    return [$resource, $storage->create_file_from_string([
        'contextid' => $context->id, 'component' => 'mod_resource', 'filearea' => 'content',
        'itemid' => 0, 'filepath' => '/', 'filename' => $filename, 'mimetype' => $mime, 'sortorder' => 1,
    ], $bytes)];
};

$browserhandoff = false;
try {
    $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
    $generator->enrol_user($learner->id, $course->id, 'student');
    [$document, $file] = $createfile('citation-source.pdf', 'application/pdf', $pdf);
    $samples = str_repeat("\0", 128000);
    $waveformat = 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16) . 'data' . pack('V', strlen($samples));
    $wav = 'RIFF' . pack('V', strlen($waveformat) + strlen($samples)) . $waveformat . $samples;
    [$recording, $audio] = $createfile('citation-source.wav', 'audio/wav', $wav);
    $fingerprint = hash('sha256', $wav);
    $CFG->forced_plugin_settings['local_rayeshcore']['synthetic_media_enabled'] = 1;
    $CFG->forced_plugin_settings['local_rayeshcore']['synthetic_media_hashes'] = $fingerprint;
    \core\session\manager::set_user($teacher);
    $courseid = (int) $course->id;
    $source = source_registry::register($courseid, $document->cmid, $file->get_id());
    $page = ['page' => 2, 'paragraph' => 1, 'text' => 'Second page', 'language' => 'und'];
    $pdfpublication = document_evidence::release($courseid, (int) $source->id, [$page],
        hash('sha256', json_encode([$page], JSON_THROW_ON_ERROR)));
    $audiosource = source_registry::register($courseid, $recording->cmid, $audio->get_id());
    $package = artifact_registry::create_package($courseid, 'Citation test package');
    $artifact = artifact_registry::create_artifact($courseid, $package->id, 'transcript', 'Citation test transcript');
    $introsegment = ['startMs' => 0, 'endMs' => 1100, 'text' => 'First approved segment', 'language' => 'en',
        'speaker' => 'Private speaker metadata', 'confidence' => 0.9];
    $segment = ['startMs' => 2200, 'endMs' => 3500, 'text' => 'بخش تأییدشده <em>الف</em>', 'language' => 'fa'];
    $candidate = transcript_candidate::revise_segments([
        'sourceRevisionId' => (int) $audiosource->id, 'fingerprint' => $fingerprint,
        'durationMs' => 4000, 'requestedRange' => ['startMs' => 0, 'endMs' => 4000], 'localmedia' => true,
    ], [$introsegment, $segment]);
    $initial = artifact_registry::add_revision($courseid, $artifact->id, $candidate, [(int) $audiosource->id]);
    $correction = [
        'segment0text' => $introsegment['text'], 'segment0language' => 'en',
        'segment1text' => $segment['text'], 'segment1language' => 'fa',
        'gap0text' => '', 'gap0language' => 'en', 'gap1text' => '', 'gap1language' => 'en',
    ];
    $reviewed = transcript_editor::save($courseid, $initial->id, $correction);
    $approval = release_authorization::approve($courseid, $reviewed->id, $reviewed->contenthash, 'transcript');
    $section = $DB->get_field('course_sections', 'id', ['course' => $courseid, 'section' => 1], MUST_EXIST);
    $textpublication = transcript_publication::publish($courseid, $reviewed->id, 'Reviewed transcript', (int) $section, 0);
    $group = $generator->create_group(['courseid' => $courseid]);
    $generator->create_group_member(['groupid' => $group->id, 'userid' => $teacher->id]);
    $generator->create_group_member(['groupid' => $group->id, 'userid' => $learner->id]);
    $plainartifact = artifact_registry::create_artifact($courseid, $package->id, 'transcript', 'Plain transcript');
    $plainintro = ['text' => 'Plain transcript opening'] + $introsegment;
    $plaindraft = transcript_candidate::revise_segments($candidate, [$plainintro, $segment]);
    $plaininitial = artifact_registry::add_revision($courseid, $plainartifact->id, $plaindraft, [(int) $audiosource->id]);
    $plain = transcript_editor::save($courseid, $plaininitial->id, ['segment0text' => $plainintro['text']] + $correction);
    release_authorization::approve($courseid, $plain->id, $plain->contenthash, 'transcript');
    $plainpublication = transcript_publication::publish($courseid, $plain->id, 'Plain transcript', (int) $section,
        (int) $group->id, format: 'plain');
    // Create the same approved source reference as the local playback preparation flow without provider calls.
    $audiopublication = $DB->insert_record('local_rayeshcore_publications', (object) [
        'revisionid' => $reviewed->id, 'approvalid' => $approval->id,
        'receiptkey' => hash('sha256', "assistant-transcript:$courseid:$audiosource->id:$reviewed->id"),
        'component' => 'local_rayeshcore_transcript', 'nativecmid' => $recording->cmid, 'nativeinstanceid' => $recording->id,
        'status' => 'published', 'nativehash' => $reviewed->contenthash, 'timecreated' => time(), 'timemodified' => time(),
    ]);

    $sources = [
        $pdfpublication => $page, $audiopublication => $segment, $textpublication->id => $segment,
        $plainpublication->id => $segment,
    ];
    $anchors = [];
    foreach ($sources as $publicationid => $passage) {
        $snapshot = course_knowledge::indexable($courseid, $publicationid);
        $assert($snapshot !== null, 'Expected one approved native citation source.');
        $DB->insert_record(course_knowledge::TABLE, (object) [
            'courseid' => $courseid, 'publicationid' => $publicationid, 'revisionid' => $snapshot['artifactRevisionId'],
            'sourceid' => $snapshot['sourceRevisionId'], 'fingerprint' => $snapshot['fingerprint'],
            'processingorigin' => 'moodle-local', 'state' => 'ready', 'timemodified' => time(),
        ]);
        $anchors[] = $passage + $snapshot;
    }
    $assistant = add_moduleinfo((object) [
        'course' => $courseid, 'section' => 1, 'modulename' => 'rayeshassistant', 'name' => 'Assistant citation viewer',
        'module' => $DB->get_field('modules', 'id', ['name' => 'rayeshassistant'], MUST_EXIST),
        'visible' => 1, 'visibleoncoursepage' => 1, 'mode' => 'explain', 'sourceids' => array_keys($sources), 'retentiondays' => 7,
    ], $course);

    $login = static function (stdClass $user) use ($assert, $password, $port, $request): CurlHandle {
        $client = curl_init();
        curl_setopt_array($client, [
            CURLOPT_CONNECT_TO => ["127.0.0.1:$port:127.0.0.1:80"], CURLOPT_COOKIEFILE => '',
            CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 15,
        ]);
        $url = new moodle_url('/login/index.php');
        [, $form] = $request($client, $url);
        preg_match('/<input[^>]+name="logintoken"[^>]+value="([^"]+)"/i', $form, $token);
        $assert(!empty($token[1]), 'Native Moodle login did not provide a session token.');
        [, $home] = $request($client, $url, ['username' => $user->username, 'password' => $password, 'logintoken' => $token[1]]);
        $assert(str_contains($home, '/login/logout.php'), 'The isolated actor did not sign in.');
        return $client;
    };

    $client = $login($learner);
    [$pdfpage, $audiopage, $textpage, $plainpage] = array_map(fn(array $anchor): moodle_url =>
        citation_link::url((int) $assistant->coursemodule, $anchor), $anchors);
    [$status, $passage] = $request($client, $pdfpage);
    $assert($status === 200 && str_contains($passage, 'Second page'), 'Expected the exact approved passage.');
    $assert($link($passage, 'citation-source') !== null, 'The native File activity link remains available.');
    $pdfhref = $link($passage, 'citation-source-at');
    $assert($pdfhref !== null && parse_url($pdfhref, PHP_URL_FRAGMENT) === 'page=2', 'Expected the source PDF to open at page 2.');
    $pdfurl = new moodle_url($pdfhref);
    [$status, $bytes, $headers] = $request($client, $pdfurl);
    $assert($status === 200 && hash('sha256', $bytes) === hash('sha256', $pdf), 'Expected original approved PDF bytes.');
    $assert(str_contains($headers, 'Content-Type: application/pdf')
        && str_contains($headers, 'Content-Disposition: inline'), 'Expected inline PDF content.');
    $assert(str_contains($headers, 'Cache-Control: private, no-store'), 'The approved PDF must not be cached.');
    [$status, $passage] = $request($client, $audiopage);
    $assert($status === 200 && str_contains($passage, s($segment['text'])), 'Expected the approved recording passage.');
    $assert($link($passage, 'citation-transcript') === null, 'A recording-backed citation must not offer a published TXT view.');
    [$status, $body] = $request($client, new moodle_url($audiopage, ['transcript' => 1]));
    $assert($status === 404 && !str_contains($body, $introsegment['text']),
        'A recording-backed citation must not disclose other segments through the published TXT route.');
    $audiohref = $link($passage, 'citation-source-at');
    $assert($audiohref !== null && parse_url($audiohref, PHP_URL_FRAGMENT) === 't=2.200,3.500',
        'Expected the authorized audio to open at the exact cited interval.');
    $audiourl = new moodle_url($audiohref);
    [$status, $bytes, $headers] = $request($client, $audiourl);
    $assert($status === 200 && hash('sha256', $bytes) === $fingerprint, 'Expected original approved WAV bytes.');
    $assert(str_contains($headers, 'Content-Type: audio/wav')
        && str_contains($headers, 'Content-Disposition: inline'), 'Expected inline audio content.');
    [$status, $bytes, $headers] = $request($client, $audiourl, range: '10-59');
    $assert($status === 206 && $bytes === substr($wav, 10, 50)
        && str_contains($headers, 'Content-Range: bytes 10-59/' . strlen($wav)),
        'Expected Moodle to serve the requested native audio byte range.');
    $assert(str_contains($headers, 'Cache-Control: private, no-store'), 'The approved audio range must not be cached.');

    $viewerurls = [];
    foreach ([[$textpage, $textpublication, $introsegment, 'timestamped'], [$plainpage, $plainpublication, $plainintro, 'plain']]
            as [$citationpage, $publication, $intro, $format]) {
        [$status, $passage] = $request($client, $citationpage);
        $assert($status === 200 && $link($passage, 'citation-source-at') === null
            && $link($passage, 'citation-source') !== null, 'A released TXT transcript must not add an original recording link.');
        $href = $link($passage, 'citation-transcript');
        $assert($href !== null && parse_url($href, PHP_URL_FRAGMENT) === 'transcript-segment-2200-3500',
            "The $format TXT publication must add a transcript link at the exact later segment.");
        $viewerurls[$format] = new moodle_url($href);
        [$status, $view, $headers] = $request($client, $viewerurls[$format]);
        $assert($status === 200 && str_contains($headers, 'Cache-Control: private, no-store'),
            'The authenticated transcript page must be available without reusable cache.');
        $doc = new DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8">' . $view);
        $xpath = new DOMXPath($doc);
        $focused = $xpath->query('//*[@id="transcript-segment-2200-3500" and @tabindex="-1" and @autofocus]');
        $assert($focused->length === 1 && trim($focused->item(0)->textContent) === '00:02.200 – 00:03.500',
            'The requested interval must be the one focusable fragment target.');
        $first = $xpath->query('//*[@id="transcript-segment-0-1100"]/following-sibling::*[@lang="en" and @dir="auto"][1]');
        $cited = $xpath->query('//*[@id="transcript-segment-2200-3500"]/following-sibling::*[@lang="fa" and @dir="auto"][1]');
        $assert($first->length === 1 && $first->item(0)->textContent === $intro['text']
            && $cited->length === 1 && $cited->item(0)->textContent === $segment['text']
            && $cited->item(0)->getElementsByTagName('em')->length === 0,
            'Both approved texts must keep their language, direction, and escaped markup.');
        $assert(!str_contains($view, 'Private speaker metadata') && $link($view, 'citation-source-at') === null,
            'The transcript view must exclude private segment metadata and the original recording.');
        $native = new moodle_url($link($view, 'citation-source'));
        $assert((int) $native->get_param('id') === (int) $publication->nativecmid,
            'The original native File link must still name this exact TXT publication.');
        $contextid = context_module::instance($publication->nativecmid)->id;
        $nativefiles = $storage->get_area_files($contextid, 'mod_resource', 'content', 0, 'sortorder DESC', false);
        $assert(array_values(array_map(fn(stored_file $stored): string => $stored->get_filename(), $nativefiles))
            === ($format === 'plain' ? [transcript_files::TEXT] : [transcript_files::TEXT, transcript_files::CAPTIONS]),
            'Opening the transcript must preserve the native TXT and retained caption layout.');
    }
    $textpage->param('source', 1);
    [$status, $body] = $request($client, $textpage);
    $assert($status === 404 && !str_starts_with($body, 'RIFF'), 'A TXT citation must not deliver the recording.');
    $altered = new moodle_url($viewerurls['timestamped'], ['passageHash' => str_repeat('0', 64)]);
    [$status, $body] = $request($client, $altered);
    $assert($status === 404 && !str_contains($body, $introsegment['text']), 'A mismatched passage hash must deny the transcript.');

    $stale = new moodle_url($pdfurl, ['artifactRevisionId' => $anchors[0]['artifactRevisionId'] + 1]);
    [$status, $body, $headers] = $request($client, $stale, range: '0-9');
    // Moodle's fatal error renderer uses 407 on Range requests to stop Chrome PDF retries.
    $assert($status === 407 && !str_starts_with($body, '%PDF-') && !str_contains($headers, 'Content-Range:')
        && str_contains($body, 'This approved passage is unavailable.'), 'A mismatched revision must not deliver a byte range.');
    $outside = $login($outsider);
    [$status, $body] = $request($outside, $pdfurl);
    $assert($status === 303 && !str_starts_with($body, '%PDF-'), 'An unenrolled account must not receive the document.');
    [$status, $body] = $request($outside, $viewerurls['timestamped']);
    $assert($status === 303 && !str_contains($body, $introsegment['text']), 'An unenrolled account must not receive the transcript.');

    \core\session\manager::set_user($admin);
    $assert(groups_remove_member($group->id, $learner->id), 'Expected to remove the learner from the native release group.');
    [$status, $body] = $request($client, $viewerurls['plain']);
    $assert($status === 404 && !str_contains($body, $plainintro['text']), 'A saved transcript link must respect group revocation.');
    $assert(groups_add_member($group->id, $learner->id), 'Expected to restore native release group membership.');
    [$status, $body] = $request($client, $viewerurls['plain']);
    $assert($status === 200 && str_contains($body, $plainintro['text']), 'Restored group membership must allow the exact transcript.');
    $DB->set_field('resource', 'display', RESOURCELIB_DISPLAY_DOWNLOAD, ['id' => $plainpublication->nativeinstanceid]);
    [$status, $body] = $request($client, $viewerurls['plain']);
    $assert($status === 404 && !str_contains($body, $plainintro['text']), 'A changed native download policy must deny the transcript.');
    $DB->set_field('resource', 'display', RESOURCELIB_DISPLAY_EMBED, ['id' => $plainpublication->nativeinstanceid]);
    $quiz = $generator->create_module('quiz', ['course' => $courseid, 'grade' => 10, 'attempts' => 1,
        'timeopen' => time() - MINSECS, 'timeclose' => time() + HOURSECS]);
    $bank = \core_question\local\bank\question_bank_helper::create_default_open_instance($course, 'Citation fixture bank');
    $category = question_get_default_category(context_module::instance($bank->id)->id, true);
    $questionid = quiz_builder::create_question($courseid, $category, [
        'name' => 'Citation fixture question', 'qtype' => 'truefalse', 'questiontext' => 'Is two greater than one?',
        'mark' => 1.0, 'defaultmark' => 1.0, 'correctanswer' => true,
        'feedbacktrue' => '', 'feedbackfalse' => '', 'generalfeedback' => '',
    ], plaintext: true);
    quiz_add_quiz_question($questionid, $quiz);
    [$status, $body] = $request($client, $viewerurls['plain']);
    $assert($status === 404 && !str_contains($body, $plainintro['text']), 'An active graded assessment must deny the transcript.');
    set_coursemodule_visible($quiz->cmid, 0);
    [$status, $body] = $request($client, $viewerurls['plain']);
    $assert($status === 200 && str_contains($body, $plainintro['text']), 'Ending assessment protection must restore the exact page.');
    $DB->set_field('resource', 'display', RESOURCELIB_DISPLAY_DOWNLOAD, ['id' => $document->id]);
    [$status, $passage] = $request($client, $pdfpage);
    $assert($status === 200 && $link($passage, 'citation-source-at') === null
        && $link($passage, 'citation-source') !== null, 'Forced-download policy must leave only the native File link.');
    [$status, $body] = $request($client, $pdfurl);
    $assert($status === 404 && !str_starts_with($body, '%PDF-'), 'Reopening a saved seek link must respect forced-download policy.');
    $DB->set_field('resource', 'display', RESOURCELIB_DISPLAY_OPEN, ['id' => $document->id]);
    $assistantrecord = (object) [
        'course' => $courseid, 'coursemodule' => $assistant->coursemodule, 'instance' => $assistant->instance,
        'name' => $assistant->name, 'mode' => 'explain', 'retentiondays' => 7, 'sourceids' => [$audiopublication],
    ];
    rayeshassistant_update_instance($assistantrecord);
    [$status, $body] = $request($client, $pdfurl);
    $assert($status === 404 && !str_starts_with($body, '%PDF-'), 'Removing the publication from scope must block a saved seek link.');
    [$status, $body] = $request($client, $viewerurls['plain']);
    $assert($status === 404 && !str_contains($body, $plainintro['text']), 'Removal from scope must block a saved transcript link.');
    $assistantrecord->sourceids = array_keys($sources);
    rayeshassistant_update_instance($assistantrecord);

    if (getenv('RAYESH_CITATION_BROWSER_PASSWORD')) {
        $browserhandoff = true;
        echo json_encode(['learner' => $learner->username, 'pdf' => $pdfhref, 'audio' => $audiohref], JSON_THROW_ON_ERROR) . "\n";
    } else {
        set_coursemodule_visible($document->cmid, 0);
        [$status, $body] = $request($client, $pdfurl);
        $assert($status === 404 && !str_starts_with($body, '%PDF-'), 'A hidden source must not deliver bytes.');
        set_coursemodule_visible($plainpublication->nativecmid, 0);
        [$status, $body] = $request($client, $viewerurls['plain']);
        $assert($status === 404 && !str_contains($body, $plainintro['text']), 'A hidden transcript must not be delivered.');
        $contextid = context_module::instance($textpublication->nativecmid)->id;
        $published = $storage->get_file($contextid, 'mod_resource', 'content', 0, '/', transcript_files::TEXT);
        $replacement = $storage->create_file_from_string([
            'contextid' => $contextid, 'component' => 'mod_resource', 'filearea' => 'citationfixture', 'itemid' => 0,
            'filepath' => '/', 'filename' => transcript_files::TEXT,
        ], 'An unrelated TXT replacement');
        $published->replace_file_with($replacement);
        $replacement->delete();
        [$status, $body] = $request($client, $viewerurls['timestamped']);
        $assert($status === 404 && !str_contains($body, $introsegment['text']), 'Changed native TXT bytes must deny the transcript.');
        echo "PASS: exact PDF, audio and TXT destinations, native files, redacted metadata, scope and visibility.\n";
    }
} finally {
    if (!$browserhandoff) {
        \core\session\manager::set_user($admin);
        delete_course($course, false);
        foreach ([$teacher, $learner, $outsider] as $actor) {
            delete_user($actor);
        }
    }
}
