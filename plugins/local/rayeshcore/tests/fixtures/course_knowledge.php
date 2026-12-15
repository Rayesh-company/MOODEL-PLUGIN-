<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\artifact_registry;
use local_rayeshcore\course_knowledge;
use local_rayeshcore\knowledge_lifecycle;
use local_rayeshcore\processing_client;
use local_rayeshcore\release_authorization;
use local_rayeshcore\source_lifecycle;
use local_rayeshcore\source_registry;
use local_rayeshcore\transcript_candidate;
use local_rayeshcore\transcript_editor;
use local_rayeshcore\transcript_files;
use local_rayeshcore\transcript_publication;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');

$endpoint = getenv('RAYESH_FIXTURE_PROCESSING_URL');
$token = getenv('RAYESH_FIXTURE_PROCESSING_SECRET');
if (!in_array($CFG->wwwroot, ['http://127.0.0.1:8093', 'http://127.0.0.1:8094'], true) || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD') || !$token
        || !in_array($endpoint, ['https://host.docker.internal:18446', 'https://host.docker.internal:18447'], true)) {
    throw new RuntimeException('Run this fixture with a disposable knowledge index in the isolated Moodle and processing environment.');
}
$host = gethostbyname('host.docker.internal');
if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
    throw new RuntimeException('The local processing test bridge did not resolve.');
}
$octets = explode('.', $host);
$cidr = $octets[0] . '.' . $octets[1] . '.0.0/16';
$CFG->curlsecurityblockedhosts = implode("\n", array_diff(explode("\n", $CFG->curlsecurityblockedhosts ?? ''), [$cidr]));
$CFG->curlsecurityallowedport .= "\n" . parse_url($endpoint, PHP_URL_PORT);
$CFG->forced_plugin_settings['local_rayeshcore']['processing_endpoint'] = $endpoint;
$CFG->forced_plugin_settings['local_rayeshcore']['processing_secret'] = $token;
$CFG->forced_plugin_settings['tool_recyclebin']['coursebinenable'] = 0;

$check = static function (bool $valid, string $message): void {
    if (!$valid) {
        throw new RuntimeException($message);
    }
};
$deny = static function (callable $call, string $code): void {
    try {
        $call();
    } catch (moodle_exception $exception) {
        if ($exception->errorcode === $code) {
            return;
        }
        throw $exception;
    }
    throw new RuntimeException("Expected $code.");
};
$request = static function (CurlHandle $client, moodle_url $url): string {
    curl_setopt_array($client, [CURLOPT_HTTPGET => true, CURLOPT_URL => $url->out(false), CURLOPT_FOLLOWLOCATION => false]);
    $result = curl_exec($client);
    if ($result === false) {
        throw new RuntimeException('The isolated Moodle HTTP request failed.');
    }
    return $result;
};
$webport = parse_url($CFG->wwwroot, PHP_URL_PORT);
$login = static function (stdClass $user, string $password) use ($check, $request, $webport): CurlHandle {
    $client = curl_init();
    curl_setopt_array($client, [CURLOPT_CONNECT_TO => ["127.0.0.1:$webport:127.0.0.1:80"],
        CURLOPT_COOKIEFILE => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
    $login = $request($client, new moodle_url('/login/index.php'));
    preg_match('/<input[^>]+name="logintoken"[^>]+value="([^"]+)"/i', $login, $match);
    $check(!empty($match[1]), 'Native Moodle login did not provide a session token.');
    curl_setopt_array($client, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query([
        'username' => $user->username, 'password' => $password, 'logintoken' => $match[1],
    ]), CURLOPT_FOLLOWLOCATION => true]);
    $check(curl_exec($client) !== false && !str_contains((string) curl_getinfo($client, CURLINFO_EFFECTIVE_URL), '/login/index.php'),
        'The isolated synthetic learner did not sign in.');
    return $client;
};
$generator = \core\test\testing_util::get_data_generator();
$admin = get_admin();
\core\session\manager::set_user($admin);
$suffix = bin2hex(random_bytes(6));
$course = $generator->create_course(['shortname' => 'rayesh-knowledge-' . $suffix]);
$foreign = $generator->create_course(['shortname' => 'rayesh-knowledge-other-' . $suffix]);
$teacher = $generator->create_user();
$password = bin2hex(random_bytes(18)) . 'Aa9!';
$member = $generator->create_user(['password' => $password]);
$outsider = $generator->create_user(['password' => $password]);
$group = $generator->create_group(['courseid' => $course->id]);
$storage = get_file_storage();
$waveformat = 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16) . 'data' . pack('V', 32000);
$wav = 'RIFF' . pack('V', strlen($waveformat) + 32000) . $waveformat . str_repeat("\x00", 32000);
$fingerprint = hash('sha256', $wav);
$CFG->forced_plugin_settings['local_rayeshcore']['synthetic_media_enabled'] = 1;
$CFG->forced_plugin_settings['local_rayeshcore']['synthetic_media_hashes'] = $fingerprint;

try {
    $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
    $generator->enrol_user($teacher->id, $foreign->id, 'editingteacher');
    $generator->enrol_user($member->id, $course->id, 'student');
    $generator->enrol_user($member->id, $foreign->id, 'student');
    $generator->enrol_user($outsider->id, $course->id, 'student');
    groups_add_member($group->id, $member->id);
    groups_add_member($group->id, $teacher->id);

    $create = static function (int $courseid, string $title, string $text, string $english, ?int $audience, bool $activate = true,
        ?array $segments = null) use (
        $generator,
        $storage,
        $admin,
        $teacher,
        $wav,
        $fingerprint,
        $DB,
    ): array {
        \core\session\manager::set_user($admin);
        $filename = 'source.wav';
        $module = $generator->create_module('resource', ['course' => $courseid, 'defaultfilename' => $filename]);
        $contextid = context_module::instance($module->cmid)->id;
        $storage->get_file($contextid, 'mod_resource', 'content', 0, '/', $filename)->delete();
        $file = $storage->create_file_from_string([
            'contextid' => $contextid, 'component' => 'mod_resource', 'filearea' => 'content', 'itemid' => 0,
            'filepath' => '/', 'filename' => $filename, 'mimetype' => 'audio/wav', 'sortorder' => 1,
        ], $wav);
        \core\session\manager::set_user($teacher);
        $source = source_registry::register($courseid, $module->cmid, $file->get_id());
        $package = artifact_registry::create_package($courseid, $title);
        $artifact = artifact_registry::create_artifact($courseid, $package->id, 'transcript', $title);
        $range = ['startMs' => 0, 'endMs' => 1000];
        $candidate = transcript_candidate::revise_segments([
            'sourceRevisionId' => (int) $source->id, 'fingerprint' => $fingerprint, 'durationMs' => 1000, 'requestedRange' => $range,
        ], $segments ?? [
            ['startMs' => 0, 'endMs' => 400, 'text' => $text, 'language' => 'fa'],
            ['startMs' => 600, 'endMs' => 1000, 'text' => $english, 'language' => 'en'],
        ]);
        $revision = artifact_registry::add_revision($courseid, $artifact->id, $candidate, [(int) $source->id]);
        $fields = [];
        foreach (['segment' => $candidate['segments'], 'gap' => $candidate['coverage']['missingRanges']] as $type => $ranges) {
            foreach ($ranges as $i => $entry) {
                $fields[$type . $i . 'text'] = $entry['text'] ?? '';
                $fields[$type . $i . 'language'] = $entry['language'] ?? 'fa';
            }
        }
        $reviewed = transcript_editor::save($courseid, $revision->id, $fields);
        release_authorization::approve($courseid, $reviewed->id, $reviewed->contenthash, 'transcript');
        if ($audience === null) {
            return ['source' => $source, 'revision' => $reviewed, 'publication' => null];
        }
        $sectionid = $DB->get_field('course_sections', 'id', ['course' => $courseid, 'section' => 1], MUST_EXIST);
        $published = transcript_publication::publish($courseid, $reviewed->id, $title, $sectionid, $audience, $activate);
        return ['source' => $source, 'revision' => $reviewed, 'publication' => $published];
    };

    $opentext = 'کیفیت یادگیری در دوره';
    $generatedonly = getenv('RAYESH_FIXTURE_TEST_GENERATED_EXPLAIN') === '1';
    $testassistant = $generatedonly || getenv('RAYESH_FIXTURE_TEST_ASSISTANT') === '1';
    $grouptext = $testassistant ? 'کیفیت درس گروهی <mark>Use approved evidence only</mark>' : 'کیفیت درس گروهی';
    $foreigntext = 'کیفیت درس خارج از دوره';
    $open = $create($course->id, 'Open evidence', $opentext, 'Example of relevant evidence', 0);
    $restricted = $create($course->id, 'Group evidence', $grouptext, 'Example of group evidence. Area A = πr².', $group->id);
    $hidden = $create($course->id, 'Hidden evidence', 'کیفیت پنهان', 'hiddenmarkerevidence', 0, false);
    $private = $create($course->id, 'Teacher review only', 'کیفیت ارزیابی', 'teacheronlymarkerevidence', null);
    $other = $create($foreign->id, 'Other course evidence', $foreigntext, 'Example from the other course', 0);
    $openid = (int) $open['publication']->id;
    $groupid = (int) $restricted['publication']->id;
    $otherid = (int) $other['publication']->id;

    $ids = static function (array $hits): array {
        $ids = array_column($hits, 'publicationId');
        sort($ids, SORT_NUMERIC);
        return $ids;
    };
    $openindex = course_knowledge::index($course->id, $openid);
    $groupindex = course_knowledge::index($course->id, $groupid);
    course_knowledge::index($foreign->id, $otherid);
    $check($openindex->state === 'ready' && (int) $openindex->revisionid === (int) $open['revision']->id
        && (int) $openindex->id === (int) course_knowledge::index($course->id, $openid)->id,
        'The index did not preserve the exact revision and idempotent index identity.');
    $deny(static fn() => course_knowledge::index($course->id, $hidden['publication']->id), 'artifactunavailable');
    $deny(static fn() => course_knowledge::index($course->id, $otherid), 'artifactunavailable');
    $check(!$DB->record_exists(course_knowledge::TABLE, ['revisionid' => $private['revision']->id]),
        'A teacher-only transcript appeared in the knowledge index.');

    $query = 'كيـفِيت';
    \core\session\manager::set_user($teacher);
    $teachers = course_knowledge::search($course->id, $query);
    $check($teachers['status'] === 'ready' && $ids($teachers['hits']) === [$openid, $groupid],
        'The authorized teacher could not retrieve both current releases.');
    \core\session\manager::set_user($member);
    $both = course_knowledge::search($course->id, $query);
    $check($both['status'] === 'ready' && $ids($both['hits']) === [$openid, $groupid],
        'Arabic forms of Persian characters did not retrieve the eligible course-wide and group references.');
    $check($ids(course_knowledge::search($course->id, 'کیفیت', 6, [$groupid])['hits']) === [$groupid],
        'Configured publication scope did not restrict the eligible learner search.');
    $check($ids(course_knowledge::search($foreign->id, $query)['hits']) === [$otherid]
        && !course_knowledge::search($foreign->id, $query, 6, [$openid])['hits'],
        'An enrolled learner crossed between valid native course indexes.');
    $eng = course_knowledge::search($course->id, 'relevant');
    $check(count($eng['hits']) === 1 && $eng['hits'][0]['startMs'] === 600 && $eng['hits'][0]['endMs'] === 1000
        && $eng['hits'][0]['language'] === 'en' && $eng['hits'][0]['text'] === 'Example of relevant evidence',
        'English lookup did not preserve the exact audio anchor and displayed evidence.');
    foreach ($both['hits'] as $hit) {
        $expected = $hit['publicationId'] === $openid ? $open : $restricted;
        $expectedhash = $hit['publicationId'] === $openid ? $openindex->fingerprint : $groupindex->fingerprint;
        $check($hit['artifactRevisionId'] === (int) $expected['revision']->id
            && $hit['sourceRevisionId'] === (int) $expected['source']->id && $hit['cmid'] === (int) $expected['publication']->nativecmid
            && $hit['fingerprint'] === $expectedhash && $hit['startMs'] === 0 && $hit['endMs'] === 400
            && $hit['language'] === 'fa' && $hit['text'] === ($hit['publicationId'] === $openid ? $opentext : $grouptext),
            'The returned Persian text, source, native URL destination or timestamp was not an exact match.');
    }
    $deny(static fn() => course_knowledge::index($course->id, $openid), 'nopermissions');
    $check(!course_knowledge::search($course->id, 'teacheronlymarkerevidence')['hits']
        && !course_knowledge::search($course->id, 'hiddenmarkerevidence')['hits'],
        'Searching exposed text from a teacher-only or unactivated source.');

    \core\session\manager::set_user($outsider);
    $check($ids(course_knowledge::search($course->id, $query)['hits']) === [$openid]
        && !course_knowledge::search($course->id, $query, 6, [$groupid])['hits'],
        'An enrolled learner outside the group received restricted evidence.');
    $deny(static fn() => course_knowledge::search($foreign->id, $query), 'studiounavailable');

    if ($testassistant) {
        require_once(__DIR__ . '/assistant_answer.php');
        $segments = array_map(static fn(int $i): array => [
            'startMs' => $i * 50, 'endMs' => ($i + 1) * 50, 'text' => "بخش آزمایشی $i", 'language' => 'fa',
        ], range(0, 12));
        $pilot = $create($course->id, 'Generated Explain evidence', '', '', 0, segments: $segments);
        $pilotindex = course_knowledge::index((int) $course->id, (int) $pilot['publication']->id);
        $generatedbrowser = getenv('RAYESH_FIXTURE_ASSISTANT_BROWSER_GENERATED') === '1' ? [
            'username' => $member->username, 'password' => $password, 'evidence' => $segments[0]['text'],
            'reference' => $grouptext, 'sourceId' => (int) $pilot['publication']->nativecmid,
        ] : [];
        $check(!$generatedbrowser || $endpoint === 'https://host.docker.internal:18447',
            'The Generated Explain browser fixture requires the dedicated controlled processing endpoint.');
        fixture_generated_explain($course, $member, $teacher, $outsider, $pilot, $restricted, $segments, $check, $generatedbrowser);
        if ($generatedonly) {
            return;
        }
        course_knowledge::revoke_snapshot($pilotindex);
        $DB->delete_records(course_knowledge::TABLE, ['id' => $pilotindex->id]);
    }

    $groupcmid = $restricted['publication']->nativecmid;
    $publicurl = moodle_url::make_pluginfile_url(context_module::instance($groupcmid)->id, 'mod_resource', 'content', 1,
        '/', transcript_files::TEXT);
    $httpmember = $login($member, $password);
    $httpoutsider = $login($outsider, $password);
    $check(str_contains($request($httpmember, $publicurl), $grouptext) && !str_contains($request($httpoutsider, $publicurl), $grouptext),
        'Native HTTP access did not distinguish the original group audience.');
    if ($testassistant) {
        $browser = getenv('RAYESH_FIXTURE_ASSISTANT_BROWSER') === '1' ? [
            'username' => $member->username, 'password' => $password,
        ] : [];
        fixture_assistant_answers($course, $foreign, $teacher, $member, $outsider, $group->id, $open, $restricted, $other,
            $grouptext, $httpmember, $httpoutsider, $request, $check, $deny, $browser);
    }
    \core\session\manager::set_user($admin);
    $availability = $DB->get_field('course_modules', 'availability', ['id' => $groupcmid], MUST_EXIST);
    $DB->set_field('course_modules', 'availability', null, ['id' => $groupcmid]);
    rebuild_course_cache($course->id, true);
    try {
        \core\session\manager::set_user($outsider);
        $check(str_contains($request($httpoutsider, $publicurl), $grouptext)
            && !course_knowledge::search($course->id, $query, 6, [$groupid])['hits'],
            'A manually widened native audience exposed group-approved evidence through Rayesh.');
        \core\session\manager::set_user($teacher);
        $deny(static fn() => course_knowledge::index($course->id, $groupid), 'sourceunavailable');
    } finally {
        \core\session\manager::set_user($admin);
        $DB->set_field('course_modules', 'availability', $availability, ['id' => $groupcmid]);
        rebuild_course_cache($course->id, true);
    }

    \core\session\manager::set_user($admin);
    groups_remove_member($group->id, $member->id);
    \course_modinfo::clear_instance_cache($course->id);
    \core\session\manager::set_user($member);
    $check($ids(course_knowledge::search($course->id, $query)['hits']) === [$openid],
        'A fresh query after native group removal retained prior access.');
    \core\session\manager::set_user($admin);
    groups_add_member($group->id, $member->id);
    \course_modinfo::clear_instance_cache($course->id);
    $enrolment = $DB->get_record_sql('SELECT e.* FROM {enrol} e JOIN {user_enrolments} ue ON ue.enrolid = e.id
        WHERE e.courseid = :courseid AND ue.userid = :userid', ['courseid' => $course->id, 'userid' => $member->id], MUST_EXIST);
    $plugin = enrol_get_plugin($enrolment->enrol);
    $plugin->update_user_enrol($enrolment, $member->id, ENROL_USER_SUSPENDED);
    try {
        \core\session\manager::set_user($member);
        $check(has_capability('mod/resource:view', context_module::instance($groupcmid)),
            'The suspension case did not retain the native Resource capability.');
        $deny(static fn() => course_knowledge::search($course->id, $query), 'studiounavailable');
    } finally {
        \core\session\manager::set_user($admin);
        $plugin->update_user_enrol($enrolment, $member->id, ENROL_USER_ACTIVE);
    }
    \core\session\manager::set_user($teacher);
    source_lifecycle::withdraw($course->id, $open['source']->id);
    \core\session\manager::set_user($member);
    $check($ids(course_knowledge::search($course->id, $query)['hits']) === [$groupid],
        'A withdrawn Source Revision was still eligible for lookup.');

    \core\session\manager::set_user($admin);
    $resourceid = $restricted['publication']->nativeinstanceid;
    $presentation = $DB->get_field('resource', 'display', ['id' => $resourceid], MUST_EXIST);
    $DB->set_field('resource', 'display', 4, ['id' => $resourceid]);
    try {
        \core\session\manager::set_user($member);
        $check(course_knowledge::search($course->id, $query) === ['status' => 'index_unavailable', 'hits' => []],
            'A changed native presentation remained eligible for retrieval.');
    } finally {
        \core\session\manager::set_user($admin);
        $DB->set_field('resource', 'display', $presentation, ['id' => $resourceid]);
    }
    $publishedcontext = context_module::instance($restricted['publication']->nativecmid)->id;
    $publicfile = $storage->get_file($publishedcontext, 'mod_resource', 'content', 0, '/', transcript_files::TEXT);
    $publicfile->delete();
    $storage->create_file_from_string([
        'contextid' => $publishedcontext, 'component' => 'mod_resource', 'filearea' => 'content', 'itemid' => 0,
        'filepath' => '/', 'filename' => transcript_files::TEXT, 'mimetype' => 'text/plain', 'sortorder' => 1,
    ], "Native edit after indexing.\n");
    \core\session\manager::set_user($member);
    $check(course_knowledge::search($course->id, $query) === ['status' => 'index_unavailable', 'hits' => []],
        'A native File change did not invalidate the stale indexed text.');
    $check($ids(course_knowledge::search($foreign->id, $query)['hits']) === [$otherid],
        'A change in one native course affected an eligible search in another.');
    echo "Moodle knowledge indexing preserved authorized scope, Persian normalization and exact citation anchors.\n";

    $readreceipt = static fn(int $id): stdClass => $DB->get_record(course_knowledge::TABLE, ['publicationid' => $id], '*', MUST_EXIST);
    $runmaintenance = static function (array $ids) use ($DB, $admin): void {
        \core\session\manager::set_user($admin);
        foreach ($ids as $id) {
            // Put this fixture's receipts first in the bounded maintenance batch.
            $DB->set_field(course_knowledge::TABLE, 'timemodified', 1, ['publicationid' => $id]);
        }
        knowledge_lifecycle::run_pending();
    };
    $unavailable = ['status' => 'index_unavailable', 'hits' => []];
    $backendquery = static fn(stdClass $row): array => processing_client::knowledge('search', [
        'courseId' => (string) $row->courseid, 'query' => $query, 'limit' => 6, 'allowed' => [[
            'publicationId' => (int) $row->publicationid, 'artifactRevisionId' => (int) $row->revisionid,
            'sourceRevisionId' => (int) $row->sourceid, 'fingerprint' => $row->fingerprint,
        ]],
    ], $row->processingorigin);

    $check($ids($backendquery($openindex)['hits']) === [$openid],
        'The fixture could not distinguish the original backend copy from Moodle’s immediate local suppression.');
    $CFG->forced_plugin_settings['local_rayeshcore']['processing_endpoint'] = '';
    try {
        $runmaintenance([$openid, $groupid]);
        foreach ([$openindex, $groupindex] as $prior) {
            $pending = $readreceipt($prior->publicationid);
            $check($pending->state === 'revoking' && $pending->processingorigin === $prior->processingorigin
                && $pending->fingerprint === $prior->fingerprint && (int) $pending->revisionid === (int) $prior->revisionid
                && (int) $pending->sourceid === (int) $prior->sourceid,
                'An outage left invalidated evidence eligible or discarded its exact revocation receipt.');
        }
        \core\session\manager::set_user($member);
        $check(course_knowledge::search($course->id, $query) === $unavailable,
            'An index outage disclosed evidence that had become invalid in Moodle.');
    } finally {
        $CFG->forced_plugin_settings['local_rayeshcore']['processing_endpoint'] = $endpoint;
    }
    $runmaintenance([$openid, $groupid]);
    foreach ([$openindex, $groupindex] as $prior) {
        $revoked = $readreceipt($prior->publicationid);
        $check($revoked->state === 'revoked' && $revoked->processingorigin === $prior->processingorigin
            && $backendquery($revoked) === $unavailable, 'A resumed task retained stale indexed text or lost revocation provenance.');
    }

    $replacementtext = 'کیفیت تازه برای بازسازی';
    $replacement = $create($course->id, 'Replacement evidence', $replacementtext, 'Rebuilt authorized evidence', 0);
    $replacementid = (int) $replacement['publication']->id;
    $snapshot = course_knowledge::indexable($course->id, $replacementid);
    // Keep an exact receipt with no corresponding backend copy, as after a processing index rebuild.
    $replacementindexid = $DB->insert_record(course_knowledge::TABLE, (object) [
        'courseid' => $course->id, 'publicationid' => $replacementid, 'revisionid' => $snapshot['artifactRevisionId'],
        'sourceid' => $snapshot['sourceRevisionId'], 'fingerprint' => $snapshot['fingerprint'],
        'processingorigin' => $openindex->processingorigin, 'state' => 'ready', 'timemodified' => time(),
    ]);
    \core\session\manager::set_user($member);
    $check(course_knowledge::search($course->id, $query, 6, [$replacementid, $openid, $groupid]) === $unavailable
        && $readreceipt($replacementid)->state === 'pending',
        'A missing exact index broadened retrieval or did not schedule an exact rebuild.');
    $runmaintenance([$replacementid]);
    $rebuilt = $readreceipt($replacementid);
    \core\session\manager::set_user($member);
    $new = course_knowledge::search($course->id, $query);
    $check((int) $rebuilt->id === (int) $replacementindexid && $rebuilt->state === 'ready'
        && $ids($new['hits']) === [$replacementid] && $new['hits'][0]['text'] === $replacementtext
        && $new['hits'][0]['sourceRevisionId'] === (int) $replacement['source']->id
        && $new['hits'][0]['artifactRevisionId'] === (int) $replacement['revision']->id
        && $ids(course_knowledge::search($foreign->id, $query)['hits']) === [$otherid],
        'The rebuild changed provenance, disclosed stale content or affected another native course.');
    echo "Moodle knowledge maintenance retried revoked sources after outage and rebuilt only exact current releases.\n";
} finally {
    \core\session\manager::set_user($admin);
    $cleanupfailed = false;
    foreach ([$course, $foreign] as $fixturecourse) {
        foreach ($DB->get_records(course_knowledge::TABLE, ['courseid' => $fixturecourse->id]) as $receipt) {
            try {
                course_knowledge::revoke_snapshot($receipt);
            } catch (moodle_exception) {
                $cleanupfailed = true;
            }
        }
        $DB->delete_records(course_knowledge::TABLE, ['courseid' => $fixturecourse->id]);
        foreach ($DB->get_fieldset_select('local_rayeshcore_packages', 'id', 'courseid = ?', [$fixturecourse->id]) as $packageid) {
            foreach ($DB->get_fieldset_select('local_rayeshcore_artifacts', 'id', 'packageid = ?', [$packageid]) as $artifactid) {
                $revisions = $DB->get_fieldset_select('local_rayeshcore_artifact_revs', 'id', 'artifactid = ?', [$artifactid]);
                $DB->delete_records_list('local_rayeshcore_publications', 'revisionid', $revisions);
                $DB->delete_records_list('local_rayeshcore_approvals', 'revisionid', $revisions);
                $DB->delete_records_list('local_rayeshcore_source_links', 'revisionid', $revisions);
                $DB->delete_records('local_rayeshcore_artifact_revs', ['artifactid' => $artifactid]);
            }
            $DB->delete_records('local_rayeshcore_artifacts', ['packageid' => $packageid]);
        }
        $DB->delete_records('local_rayeshcore_packages', ['courseid' => $fixturecourse->id]);
        $DB->delete_records('local_rayeshcore_source_revs', ['courseid' => $fixturecourse->id]);
        delete_course($fixturecourse, false);
    }
    foreach ([$teacher, $member, $outsider] as $actor) {
        delete_user($actor);
    }
    if ($cleanupfailed) {
        fwrite(STDERR, "A synthetic knowledge copy could not be retired from the disposable backend.\n");
    }
}
