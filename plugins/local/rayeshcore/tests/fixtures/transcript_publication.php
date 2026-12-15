<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\artifact_registry;
use local_rayeshcore\course_jobs;
use local_rayeshcore\privacy\user_erasure;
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
require_once($CFG->libdir . '/completionlib.php');

$corpus = getenv('RAYESH_FIXTURE_MEDIA_DIR');
if (!in_array($CFG->wwwroot, ['http://127.0.0.1:8093', 'http://127.0.0.1:8094'], true) || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD') || !$corpus) {
    throw new RuntimeException('Run this fixture only in the isolated Moodle and synthetic media environment.');
}

$recordings = json_decode(file_get_contents($corpus . '/manifest.json'), true, flags: JSON_THROW_ON_ERROR)['recordings'];
$clip = array_column($recordings, null, 'id')['mixed-gradient'];
$wav = file_get_contents($corpus . '/mixed-gradient.wav');
if (hash('sha256', $wav) !== $clip['sha256']) {
    throw new RuntimeException('The local fixture recording is not the expected synthetic WAV.');
}
$CFG->forced_plugin_settings['local_rayeshcore']['synthetic_media_enabled'] = 1;
$CFG->forced_plugin_settings['local_rayeshcore']['synthetic_media_hashes'] = $clip['sha256'];
$CFG->forced_plugin_settings['tool_recyclebin']['coursebinenable'] = 0;
$endpoint = getenv('RAYESH_FIXTURE_PROCESSING_URL');
$token = getenv('RAYESH_FIXTURE_PROCESSING_SECRET');
if ($endpoint || $token) {
    if ($endpoint !== 'https://host.docker.internal:18446' || !$token) {
        throw new RuntimeException('The optional quiz reuse check requires the isolated processing endpoint.');
    }
    $host = gethostbyname('host.docker.internal');
    if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        throw new RuntimeException('The local processing test bridge did not resolve.');
    }
    $octets = explode('.', $host);
    $cidr = $octets[0] . '.' . $octets[1] . '.0.0/16';
    $CFG->curlsecurityblockedhosts = implode("\n", array_diff(explode("\n", $CFG->curlsecurityblockedhosts ?? ''), [$cidr]));
    $CFG->curlsecurityallowedport .= "\n18446";
    $CFG->forced_plugin_settings['local_rayeshcore']['processing_endpoint'] = $endpoint;
    $CFG->forced_plugin_settings['local_rayeshcore']['processing_secret'] = $token;
}

$assert = static function (bool $valid, string $message): void {
    if (!$valid) {
        throw new RuntimeException($message);
    }
};
$expect = static function (callable $call, string $code): void {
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
$request = static function (CurlHandle $client, moodle_url $url): array {
    curl_setopt_array($client, [CURLOPT_HTTPGET => true, CURLOPT_URL => $url->out(false), CURLOPT_FOLLOWLOCATION => false]);
    $body = curl_exec($client);
    if ($body === false) {
        throw new RuntimeException('The isolated Moodle HTTP request failed.');
    }
    return ['body' => $body, 'code' => curl_getinfo($client, CURLINFO_RESPONSE_CODE),
        'type' => curl_getinfo($client, CURLINFO_CONTENT_TYPE)];
};
$login = static function (stdClass $user, string $password) use ($assert, $request): CurlHandle {
    $url = new moodle_url('/login/index.php');
    $port = parse_url($url->out(false), PHP_URL_PORT);
    $client = curl_init();
    curl_setopt_array($client, [
        CURLOPT_CONNECT_TO => ["127.0.0.1:$port:127.0.0.1:80"],
        CURLOPT_COOKIEFILE => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
    ]);
    $login = $request($client, $url);
    preg_match('/<input[^>]+name="logintoken"[^>]+value="([^"]+)"/i', $login['body'], $match);
    $assert($login['code'] === 200 && !empty($match[1]), 'Native Moodle login did not provide a session token.');
    curl_setopt_array($client, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['username' => $user->username, 'password' => $password, 'logintoken' => $match[1]]),
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    $body = curl_exec($client);
    $assert($body !== false && !str_contains((string) curl_getinfo($client, CURLINFO_EFFECTIVE_URL), '/login/index.php'),
        'The isolated synthetic learner did not sign in.');
    return $client;
};

$generator = \core\test\testing_util::get_data_generator();
$admin = get_admin();
\core\session\manager::set_user($admin);
$password = bin2hex(random_bytes(18)) . 'Aa9!';
$course = $generator->create_course(['shortname' => 'rayesh-transcript-' . bin2hex(random_bytes(6)), 'enablecompletion' => 1]);
$teacher = $generator->create_user(['password' => $password]);
$releaser = $generator->create_user();
$member = $generator->create_user(['password' => $password]);
$outsider = $generator->create_user(['password' => $password]);
$group = $generator->create_group(['courseid' => $course->id]);
$storage = get_file_storage();
$roleid = null;
try {
    $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
    $generator->enrol_user($releaser->id, $course->id, 'editingteacher');
    $generator->enrol_user($member->id, $course->id, 'student');
    $generator->enrol_user($outsider->id, $course->id, 'student');
    groups_add_member($group, $member);
    $httpmember = $login($member, $password);
    $httpoutsider = $login($outsider, $password);
    $httpteacher = $login($teacher, $password);
    $module = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => 'original.wav']);
    $context = context_module::instance($module->cmid);
    $storage->get_file($context->id, 'mod_resource', 'content', 0, '/', 'original.wav')->delete();
    $original = $storage->create_file_from_string([
        'contextid' => $context->id, 'component' => 'mod_resource', 'filearea' => 'content', 'itemid' => 0,
        'filepath' => '/', 'filename' => 'original.wav', 'mimetype' => 'audio/wav', 'sortorder' => 1,
    ], $wav);
    $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 1], '*', MUST_EXIST);
    \core\session\manager::set_user($teacher);
    $source = source_registry::register($course->id, $module->cmid, $original->get_id());
    $package = artifact_registry::create_package($course->id, 'Transcript publication qualification');
    $artifact = artifact_registry::create_artifact($course->id, $package->id, 'transcript', 'Reviewed transcript');
    $range = $clip['requestedRange'];
    $candidate = transcript_candidate::revise_segments([
        'kind' => 'transcript_candidate', 'sourceRevisionId' => (int) $source->id, 'fingerprint' => $clip['sha256'],
        'durationMs' => $clip['durationMs'], 'requestedRange' => $range,
    ], $clip['segments']);
    $revision = artifact_registry::add_revision($course->id, $artifact->id, $candidate, [(int) $source->id]);
    $fields = [];
    foreach ($candidate['segments'] as $index => $segment) {
        $fields['segment' . $index . 'language'] = $segment['language'];
        $fields['segment' . $index . 'text'] = $segment['text'];
    }
    foreach ($candidate['coverage']['missingRanges'] as $index => $unused) {
        $fields['gap' . $index . 'language'] = 'fa';
        $fields['gap' . $index . 'text'] = '';
    }
    $marker = 'قاعده α --> β < 3 & 4';
    $fields['segment0text'] = $marker;
    $reviewed = transcript_editor::save($course->id, $revision->id, $fields);
    $reviewurl = new moodle_url('/local/rayeshcore/transcript.php', ['id' => $course->id, 'revision' => $reviewed->id]);
    $downloadurl = new moodle_url($reviewurl, ['download' => 1]);
    $savedfiles = transcript_files::render(json_decode($reviewed->payloadjson, true, flags: JSON_THROW_ON_ERROR));
    $download = $request($httpteacher, $downloadurl);
    $assert($download['code'] === 200 && $download['body'] === $savedfiles[transcript_files::TEXT]
        && str_starts_with($download['type'], 'text/plain'), 'The teacher could not export the saved version as TXT.');
    $assert(!str_contains($request($httpmember, $downloadurl)['body'], $marker),
        'The teacher-only download exposed the saved transcript to a student.');
    $expectedtitle = 'Approved transcript';
    $publish = static fn(int $audience, bool $activate = true): stdClass => transcript_publication::publish(
        $course->id, $reviewed->id, $expectedtitle, $section->id, $audience, $activate, format: 'text',
    );
    $expect(static fn() => $publish(0), 'releaseunapproved');
    release_authorization::approve($course->id, $reviewed->id, $reviewed->contenthash, 'transcript');

    $hidden = $publish(0, false);
    $url = static fn(stdClass $receipt, string $name): moodle_url => moodle_url::make_pluginfile_url(
        context_module::instance($receipt->nativecmid)->id, 'mod_resource', 'content', 1, '/', $name,
    );
    $texturl = $url($hidden, transcript_files::TEXT);
    $vtturl = $url($hidden, transcript_files::CAPTIONS);
    $assert($hidden->status === 'publishing_hidden' && !$DB->get_field('course_modules', 'visible', ['id' => $hidden->nativecmid]),
        'The initial publication was visible before activation.');
    foreach ([$texturl, $vtturl] as $fileurl) {
        $response = $request($httpmember, $fileurl);
        $assert(!str_contains($response['body'], $marker) && !str_contains($response['body'], "WEBVTT\n"),
            'A hidden Native File response exposed its bytes.');
    }
    \core\session\manager::set_user($member);
    $expect(static fn() => $publish(0), 'nopermissions');
    \core\session\manager::set_user($teacher);
    $open = $publish(0);
    $repeat = $publish(0);
    $assert($open->status === 'published' && (int) $open->id === (int) $hidden->id && (int) $repeat->id === (int) $open->id
        && (int) $repeat->nativecmid === (int) $hidden->nativecmid, 'Activation or retry created another native publication.');

    $text = $request($httpmember, $texturl);
    $assert(!str_starts_with($request($httpmember, $vtturl)['body'], "WEBVTT\n"),
        'A new native File gave the learner a second download.');
    $assert($text['code'] === 200 && str_starts_with($text['type'], 'text/plain') && str_contains($text['body'], $marker)
        && str_contains($text['body'], '00:00:03.938') && str_contains($text['body'], '00:00:05.138'),
        'The native TXT response lost the reviewed text or gap boundaries.');
    $page = $request($httpmember, new moodle_url('/mod/resource/view.php', ['id' => $open->nativecmid]));
    $assert($page['code'] === 200 && !str_contains($page['body'], 'captions.vtt') && str_contains($page['body'], 'transcript.txt'),
        'The native File page did not expose a single transcript download.');

    $legacytitle = 'Legacy transcript with captions';
    $legacy = transcript_publication::publish($course->id, $reviewed->id, $legacytitle, $section->id, 0, false, format: 'text');
    $legacycontext = context_module::instance($legacy->nativecmid);
    $storage->create_file_from_string([
        'contextid' => $legacycontext->id, 'component' => 'mod_resource', 'filearea' => 'content',
        'itemid' => 0, 'filepath' => '/', 'filename' => transcript_files::CAPTIONS, 'mimetype' => 'text/vtt', 'sortorder' => 0,
    ], $savedfiles[transcript_files::CAPTIONS]);
    $intro = transcript_publication::caption_intro($legacycontext->id, 1);
    $DB->set_field('resource', 'intro', $intro, ['id' => $legacy->nativeinstanceid]);
    ksort($savedfiles);
    $DB->set_field('local_rayeshcore_publications', 'nativehash',
        hash('sha256', json_encode([$intro, $savedfiles], JSON_THROW_ON_ERROR)), ['id' => $legacy->id]);
    $legacyopen = transcript_publication::publish($course->id, $reviewed->id, $legacytitle, $section->id, 0, format: 'text');
    $assert((int) $legacyopen->id === (int) $legacy->id && $legacyopen->status === 'published',
        'The legacy staged release could not activate with its original receipt.');
    $vtt = $request($httpmember, $url($legacyopen, transcript_files::CAPTIONS));
    $assert($vtt['code'] === 200 && str_starts_with($vtt['type'], 'text/vtt') && str_starts_with($vtt['body'], "WEBVTT\n\n")
        && substr_count($vtt['body'], ' --> ') === count($candidate['segments'])
        && str_contains($vtt['body'], '<lang fa>قاعده α --&gt; β &lt; 3 &amp; 4</lang>')
        && str_contains($vtt['body'], '<lang en>Gradient descent'), 'The native caption response lost timing, escaping or language.');
    foreach ($candidate['segments'] as $segment) {
        $clock = static fn(int $ms): string => sprintf('00:00:%02d.%03d', intdiv($ms, 1000), $ms % 1000);
        $assert(str_contains($vtt['body'], $clock($segment['startMs']) . ' --> ' . $clock($segment['endMs'])),
            'A captured WebVTT cue does not match the reviewed millisecond anchor.');
    }
    $restricted = $publish($group->id);
    $restrictedurl = $url($restricted, transcript_files::TEXT);
    $permitted = $request($httpmember, $restrictedurl);
    $denied = $request($httpoutsider, $restrictedurl);
    $assert($permitted['code'] === 200 && str_contains($permitted['body'], $marker)
        && !str_contains($denied['body'], $marker), 'The native File did not enforce membership in the approved audience.');
    $textfile = static fn(stdClass $receipt): stored_file => $storage->get_file(
        context_module::instance($receipt->nativecmid)->id, 'mod_resource', 'content', 0, '/', transcript_files::TEXT,
    );
    $expect(static fn() => source_registry::register($course->id, $restricted->nativecmid, $textfile($restricted)->get_id()),
        'sourceunavailable');
    $releasedsource = source_registry::register($course->id, $open->nativecmid, $textfile($open)->get_id());
    $assert((int) $releasedsource->id !== (int) $source->id && $releasedsource->fingerprint === hash('sha256', $text['body']),
        'The course-wide approved text did not become a distinct exact Source Revision.');

    if ($endpoint) {
        $jobid = course_jobs::enqueue($course->id, $releasedsource->id, null, $package->id, [
            'title' => 'Practice from reviewed transcript', 'language' => 'fa', 'count' => 1, 'types' => ['truefalse'],
        ]);
        \core\session\manager::set_user($admin);
        $deadline = hrtime(true) + 10_000_000_000;
        do {
            $DB->set_field('local_rayeshcore_jobs', 'nextdispatch', time(), ['id' => $jobid]);
            course_jobs::run_pending('quiz');
            $job = $DB->get_record('local_rayeshcore_jobs', ['id' => $jobid], '*', MUST_EXIST);
            if (course_jobs::cancellable($job->state)) {
                usleep(200_000);
            }
        } while (course_jobs::cancellable($job->state) && hrtime(true) < $deadline);
        \core\session\manager::set_user($teacher);
        $assert($job->state === 'succeeded' && $job->revisionid !== null, 'Quiz reuse failed from the approved transcript Source.');
        $quiz = json_decode(artifact_registry::get_revision($course->id, $job->revisionid)->payloadjson, true, flags: JSON_THROW_ON_ERROR);
        $assert($quiz['sourceRevisionId'] === (int) $releasedsource->id && $quiz['fingerprint'] === $releasedsource->fingerprint
            && str_contains($text['body'], $quiz['questions'][0]['evidence']['quote']),
            'Generated quiz evidence did not match the exact approved transcript text.');
        echo "Detached quiz generation reused the exact approved text Source Revision.\n";
    }

    // A native capability prohibition must block the released text, even for an enrolled learner.
    \core\session\manager::set_user($admin);
    $roleid = create_role('Fixture denied File access', 'rayesh-file-denial-' . bin2hex(random_bytes(5)), '');
    $modulecontext = context_module::instance($open->nativecmid);
    role_assign($roleid, $outsider->id, $modulecontext->id);
    assign_capability('mod/resource:view', CAP_PROHIBIT, $roleid, $modulecontext->id, true);
    $denied = $request($httpoutsider, $texturl);
    $assert(!str_contains($denied['body'], $marker), 'The native file response ignored a Resource view prohibition.');
    $preview = $request($httpmember, $reviewurl);
    $assert(!str_contains($preview['body'], $marker), 'The teacher-only transcript review was exposed to a student.');

    $stage = static fn(string $title, bool $activate = false): stdClass => transcript_publication::publish(
        $course->id, $reviewed->id, $title, $section->id, 0, $activate,
    );
    \core\session\manager::set_user($teacher);
    foreach (['display' => RESOURCELIB_DISPLAY_DOWNLOAD, 'displayoptions' => serialize(['printintro' => 0]),
            'introformat' => FORMAT_PLAIN, 'filterfiles' => 1] as $field => $changed) {
        $title = 'Changed native transcript ' . $field;
        $drift = $stage($title);
        $DB->set_field('resource', $field, $changed, ['id' => $drift->nativeinstanceid]);
        $expect(static fn() => $stage($title, true), 'transcriptpublicationinvalid');
    }
    $mime = $stage('Changed native transcript MIME');
    $textrecord = $storage->get_file(
        context_module::instance($mime->nativecmid)->id, 'mod_resource', 'content', 0, '/', transcript_files::TEXT,
    );
    $DB->set_field('files', 'mimetype', 'text/vtt', ['id' => $textrecord->get_id()]);
    $expect(static fn() => $stage('Changed native transcript MIME', true), 'transcriptpublicationinvalid');

    \core\session\manager::set_user($releaser);
    $erased = $stage('Only the releaser is erased');
    $completed = $stage('Native completion must remain');
    \core\session\manager::set_user($admin);
    $DB->update_record('course_modules', (object) [
        'id' => $completed->nativecmid, 'completion' => COMPLETION_TRACKING_AUTOMATIC,
        'completionview' => COMPLETION_VIEW_REQUIRED,
    ]);
    set_coursemodule_visible($completed->nativecmid, 1);
    $request($httpmember, new moodle_url('/mod/resource/view.php', ['id' => $completed->nativecmid]));
    set_coursemodule_visible($completed->nativecmid, 0);
    $completion = ['coursemoduleid' => $completed->nativecmid, 'userid' => $member->id];
    $assert($DB->record_exists('course_modules_completion', $completion),
        'Native Moodle did not create the learner completion needed by the retirement test.');
    user_erasure::erase($course->id, [$releaser->id]);
    $assert($DB->get_field('local_rayeshcore_publications', 'status', ['id' => $erased->id]) === 'privacy_erased'
        && !$DB->record_exists('course_modules', ['id' => $erased->nativecmid]),
        'Releaser-only erasure left an unchanged hidden transcript online.');
    $assert($DB->get_field('local_rayeshcore_publications', 'status', ['id' => $completed->id]) === 'privacy_preserved'
        && $DB->record_exists('course_modules_completion', $completion),
        'Retirement did not preserve the hidden File with a learner completion.');

    \core\session\manager::set_user($teacher);
    $withdrawn = $stage('Original withdrawn before activation');
    source_lifecycle::withdraw($course->id, $source->id);
    $expect(static fn() => $stage('Original withdrawn before activation', true), 'sourcewithdrawn');
    $assert(!$DB->get_field('course_modules', 'visible', ['id' => $withdrawn->nativecmid])
        && !str_contains($request($httpmember, $url($withdrawn, transcript_files::TEXT))['body'], $marker),
        'Original withdrawal exposed the incomplete native transcript.');
    $assert($request($httpmember, $texturl)['body'] === $text['body']
        && $request($httpmember, $restrictedurl)['body'] === $permitted['body']
        && !str_contains($request($httpoutsider, $restrictedurl)['body'], $marker),
        'An independently published transcript changed files or audience after the original was withdrawn.');
    if (getenv('RAYESH_FIXTURE_PROBE_VTT') === '1') {
        echo 'CAPTION_PROBE=' . base64_encode($vtt['body']) . "\n";
    }
    echo "Native Moodle transcript publication verified teacher TXT download, single-file release, legacy retry and learner scope.\n";
} finally {
    \core\session\manager::set_user($admin);
    $cleanupfailed = false;
    foreach ($DB->get_records('local_rayeshcore_jobs', ['courseid' => $course->id]) as $job) {
        if ($endpoint && preg_match('/\A[\da-f-]{36}\z/', $job->processingorigin ?? '')) {
            try {
                processing_client::erase_submission($job->requestkey, $job->processingorigin);
            } catch (moodle_exception) {
                $cleanupfailed = true;
            }
        }
    }
    $DB->delete_records('local_rayeshcore_jobs', ['courseid' => $course->id]);
    foreach ($DB->get_records('local_rayeshcore_packages', ['courseid' => $course->id]) as $package) {
        foreach ($DB->get_records('local_rayeshcore_artifacts', ['packageid' => $package->id]) as $artifact) {
            foreach ($DB->get_records('local_rayeshcore_artifact_revs', ['artifactid' => $artifact->id]) as $revision) {
                foreach ($DB->get_records('local_rayeshcore_approvals', ['revisionid' => $revision->id]) as $approval) {
                    $DB->delete_records('local_rayeshcore_release_auths', ['approvalid' => $approval->id]);
                }
                $DB->delete_records('local_rayeshcore_publications', ['revisionid' => $revision->id]);
                $DB->delete_records('local_rayeshcore_approvals', ['revisionid' => $revision->id]);
                $DB->delete_records('local_rayeshcore_source_links', ['revisionid' => $revision->id]);
            }
            $DB->delete_records('local_rayeshcore_artifact_revs', ['artifactid' => $artifact->id]);
        }
        $DB->delete_records('local_rayeshcore_artifacts', ['packageid' => $package->id]);
    }
    $DB->delete_records('local_rayeshcore_packages', ['courseid' => $course->id]);
    $DB->delete_records('local_rayeshcore_source_revs', ['courseid' => $course->id]);
    delete_course($course, false);
    if ($roleid) {
        delete_role($roleid);
    }
    foreach ([$teacher, $releaser, $member, $outsider] as $user) {
        delete_user($user);
    }
    if ($cleanupfailed) {
        throw new RuntimeException('Could not erase synthetic job receipts from isolated processing.');
    }
}
