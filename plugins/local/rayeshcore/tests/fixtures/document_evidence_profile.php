<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use core\session\manager;
use local_aiquizgen\ai_service;
use local_rayeshcore\course_knowledge;
use local_rayeshcore\document_evidence;
use local_rayeshcore\source_preparation;
use local_rayeshcore\source_registry;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');

if (!in_array($CFG->wwwroot, ['http://127.0.0.1:8093', 'http://127.0.0.1:8097'], true)
        || $SITE->shortname !== 'rayesh-p0-001' || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD') || ai_service::avalai_configured()) {
    throw new RuntimeException('Run this fixture only in the isolated Moodle environment with provider credentials disabled.');
}

$assert = static function (bool $valid, string $message): void {
    if (!$valid) {
        throw new RuntimeException($message);
    }
};
$admin = get_admin();
manager::set_user($admin);
$generator = \core\test\testing_util::get_data_generator();
$course = $generator->create_course(['shortname' => 'document-evidence-profile-' . bin2hex(random_bytes(6))]);
$password = bin2hex(random_bytes(16)) . 'Aa9!';
$teacher = $generator->create_user(['password' => $password, 'lang' => 'en']);
$learner = $generator->create_user();
$courseid = (int) $course->id;
$CFG->forced_plugin_settings['tool_recyclebin']['coursebinenable'] = 0;
$spool = null;
$cache = null;
$cachekey = null;

try {
    $generator->enrol_user($teacher->id, $courseid, 'editingteacher');
    $generator->enrol_user($learner->id, $courseid, 'student');
    $sourceids = [];
    foreach (['legacy.pdf', 'versioned-first.pdf'] as $name) {
        manager::set_user($admin);
        $resource = $generator->create_module('resource', ['course' => $courseid, 'defaultfilename' => $name]);
        $contextid = context_module::instance($resource->cmid)->id;
        $file = get_file_storage()->get_file($contextid, 'mod_resource', 'content', 0, '/', $name);
        manager::set_user($teacher);
        $sourceids[] = (int) source_registry::register($courseid, $resource->cmid, $file->get_id())->id;
    }
    $segments = document_evidence::segments([['page' => 3, 'text' => 'شماره صفحه ۱۷']]);
    $fingerprint = hash('sha256', json_encode($segments, JSON_THROW_ON_ERROR));
    $release = static fn(int $sourceid, ?string $profile) => document_evidence::release($courseid, $sourceid, $segments,
        $fingerprint, $profile);
    $receipts = 'local_rayeshcore_publications';
    $anchors = [];
    foreach ($sourceids as $index => $sourceid) {
        $profile = $index === 0 ? null : source_preparation::PDF_PROFILE;
        $otherprofile = $index === 0 ? source_preparation::PDF_PROFILE : null;
        $historic = $release($sourceid, $profile);
        $oldkey = hash('sha256', "document:$courseid:$sourceid:$fingerprint");
        $DB->set_field($receipts, 'receiptkey', $oldkey, ['id' => $historic]);
        $assert($release($sourceid, $profile) === $historic, 'A historical Approval was not reused for its own profile.');
        $new = $release($sourceid, $otherprofile);
        $assert($new !== $historic, 'Identical excerpts from different extractor profiles reused the same Approval.');
        $assert($release($sourceid, $otherprofile) === $new,
            'Repeating an Approval for the same extractor profile was not idempotent.');
        $oldreceipt = $DB->get_record($receipts, ['id' => $historic], '*', MUST_EXIST);
        $newreceipt = $DB->get_record($receipts, ['id' => $new], '*', MUST_EXIST);
        $assert($oldreceipt->receiptkey === $oldkey && $oldreceipt->revisionid !== $newreceipt->revisionid
            && $oldreceipt->approvalid !== $newreceipt->approvalid, 'The historic Approval or its receipt was overwritten.');
        if ($index === 0) {
            $legacyreceipt = $oldreceipt;
            $pdfiumreceipt = $newreceipt;
        }
        foreach ([$oldreceipt, $newreceipt] as $entry) {
            // Seed only the index identity. This fixture sends no text to an embedding provider.
            $DB->insert_record(course_knowledge::TABLE, (object) [
                'courseid' => $courseid, 'publicationid' => $entry->id, 'revisionid' => $entry->revisionid,
                'sourceid' => $sourceid, 'fingerprint' => $fingerprint, 'processingorigin' => 'moodle-local',
                'state' => 'ready', 'timemodified' => time(),
            ]);
            $anchor = ['publicationId' => (int) $entry->id, 'artifactRevisionId' => (int) $entry->revisionid,
                'sourceRevisionId' => $sourceid, 'fingerprint' => $fingerprint] + $segments[0];
            unset($anchor['text']);
            $anchors[$entry->id] = [$anchor];
        }
    }

    $assert(count(course_knowledge::publications($courseid)) === 4,
        'A current or historical Publication is missing from Course knowledge.');

    // Keep the browser's legacy review open while the worker result changes to the identical PDFium excerpts.
    $sourceid = $sourceids[0];
    $file = source_registry::resolve($courseid, $sourceid);
    $spool = source_preparation::directory($courseid, $sourceid);
    $request = ['version' => 1, 'courseid' => $courseid, 'sourceid' => $sourceid, 'kind' => 'pdf',
        'contenthash' => $file->get_contenthash(), 'fingerprint' => hash('sha256', $file->get_content())];
    $pages = [['page' => 3, 'text' => $segments[0]['text']]];
    $save = static function (string $directory, array $identity) use ($pages, $assert): void {
        $assert(file_put_contents("$directory/request.json", json_encode($identity, JSON_THROW_ON_ERROR)) !== false,
            'Could not stage synthetic preparation request.');
        $output = json_encode($identity + ['pages' => $pages], JSON_THROW_ON_ERROR);
        $assert(file_put_contents("$directory/result.json", $output) !== false,
            'Could not stage synthetic preparation output.');
    };
    $save($spool, $request);

    $client = curl_init();
    $port = parse_url($CFG->wwwroot, PHP_URL_PORT);
    curl_setopt_array($client, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_TIMEOUT => 15,
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECT_TO => ["127.0.0.1:$port:127.0.0.1:80"]]);
    $page = static function (moodle_url $url, ?array $form = null) use ($client, $assert): string {
        curl_setopt($client, CURLOPT_URL, $url->out(false));
        if ($form === null) {
            curl_setopt($client, CURLOPT_HTTPGET, true);
        } else {
            curl_setopt($client, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        $body = curl_exec($client);
        $assert(is_string($body), 'The isolated native Moodle request failed.');
        return $body;
    };
    $read = static function (string $body): DOMXPath {
        $dom = new DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8">' . $body, LIBXML_NOERROR | LIBXML_NOWARNING);
        return new DOMXPath($dom);
    };
    $login = new moodle_url('/login/index.php');
    $token = $read($page($login))->evaluate('string(//input[@name="logintoken"]/@value)');
    $assert($token !== '', 'Native Moodle login did not provide a session token.');
    $page($login, ['username' => $teacher->username, 'password' => $password, 'logintoken' => $token]);
    $url = new moodle_url('/local/rayeshcore/prepare.php', ['id' => $courseid, 'source' => $sourceid]);
    $approveform = '//form[.//input[@name="action" and @value="approve"]]';
    $oldform = $read($page($url));
    $oldhash = $oldform->evaluate("string($approveform//input[@name='hash']/@value)");
    $sesskey = $oldform->evaluate("string($approveform//input[@name='sesskey']/@value)");
    $assert($oldhash === $fingerprint && $sesskey !== '',
        'The legacy review did not use an authorized form and its original hash.');
    $newspool = make_temp_directory("rayesh-avalai-preparation/$courseid-$sourceid/" . source_preparation::PDF_PROFILE);
    $save($newspool, $request + ['extractorProfile' => source_preparation::PDF_PROFILE]);
    $currentform = $read($page($url));
    $newhash = $currentform->evaluate("string($approveform//input[@name='hash']/@value)");
    $newsesskey = $currentform->evaluate("string($approveform//input[@name='sesskey']/@value)");
    $assert($newhash !== '' && $newhash !== $oldhash && $newsesskey !== '',
        'The new review did not have its own authorized form and profile-specific hash.');
    $response = $page($url, ['action' => 'approve', 'hash' => $oldhash, 'sesskey' => $sesskey]);
    $assert(str_contains($response, s(get_string('sourcechanged', 'local_rayeshcore'))),
        'The stale teacher review did not fail before approval.');

    // Let the real indexing route finish using vectors for this exact synthetic Publication only.
    $pdfiumindex = ['publicationid' => $pdfiumreceipt->id, 'courseid' => $courseid];
    $legacyindex = ['publicationid' => $legacyreceipt->id, 'courseid' => $courseid];
    $legacystate = $DB->get_record(course_knowledge::TABLE, $legacyindex, '*', MUST_EXIST);
    $DB->set_field(course_knowledge::TABLE, 'state', 'pending', $pdfiumindex);
    $cache = cache::make('local_rayeshcore', 'avalaivectors');
    $cachekey = hash('sha256', implode('/', [$courseid, $pdfiumreceipt->id, $pdfiumreceipt->revisionid, $sourceid, $fingerprint]));
    $assert($cache->set($cachekey, ['space' => ['models/gemini-embedding-001', 256, 1],
        'vectors' => [array_fill(0, 256, 1 / 16)]]), 'Could not seed the synthetic PDFium vectors.');

    $response = $page($url, ['action' => 'approve', 'hash' => $newhash, 'sesskey' => $newsesskey]);
    $assert(parse_url(curl_getinfo($client, CURLINFO_EFFECTIVE_URL), PHP_URL_PATH) === '/local/rayeshcore/knowledge.php'
        && str_contains($response, s(get_string('documentready', 'local_rayeshcore'))),
        'The refreshed teacher review did not reach Course knowledge with a successful approval.');
    $indexed = $DB->record_exists(course_knowledge::TABLE,
        $pdfiumindex + ['state' => 'ready', 'revisionid' => $pdfiumreceipt->revisionid]);
    $assert(str_contains($response, s(get_string('pdfupdatedpublication', 'local_rayeshcore'))) && $indexed,
        'The refreshed teacher review did not index the expected PDFium Publication.');
    $assert($DB->get_record($receipts, ['id' => $legacyreceipt->id], '*', MUST_EXIST) == $legacyreceipt
        && $DB->get_record(course_knowledge::TABLE, $legacyindex, '*', MUST_EXIST) == $legacystate,
        'The refreshed teacher review changed the legacy Publication or knowledge index.');

    manager::set_user($learner);
    $eligible = array_map('intval', array_keys($anchors));
    $history = course_knowledge::reauthorize_history($courseid, $anchors, $eligible);
    foreach ($eligible as $id) {
        $assert(($history[$id][0]['text'] ?? null) === $segments[0]['text'], 'An exact historical citation was lost.');
        $assert((course_knowledge::reauthorize_history($courseid, $anchors, array_diff($eligible, [$id]))[$id] ?? []) === [],
            'An unselected publication with identical text authorized the historical citation.');
    }
    echo "PASS: separate extractor Approvals, stale and refreshed teacher reviews, idempotent receipts, exact history scope.\n";
} finally {
    if ($cachekey !== null) {
        $cache->delete($cachekey);
    }
    if ($spool !== null) {
        remove_dir($spool);
    }
    manager::set_user($admin);
    delete_course($course, false);
    delete_user($teacher);
    delete_user($learner);
}
