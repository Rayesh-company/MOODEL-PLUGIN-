<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\artifact_registry;
use local_rayeshcore\course_jobs;
use local_rayeshcore\media_source;
use local_rayeshcore\processing_client;
use local_rayeshcore\source_registry;
use local_rayeshcore\task\reconcile_jobs;
use local_rayeshcore\task\reconcile_media_jobs;
use local_rayeshcore\transcript_candidate;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');

$endpoint = getenv('RAYESH_FIXTURE_PROCESSING_URL');
$token = getenv('RAYESH_FIXTURE_PROCESSING_SECRET');
$corpus = getenv('RAYESH_FIXTURE_MEDIA_DIR');
if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD') || !$token || !$corpus
        || $endpoint !== 'https://host.docker.internal:18446') {
    throw new RuntimeException('Run this fixture only in the isolated Moodle and media worker environment.');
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
$CFG->forced_plugin_settings['local_rayeshcore']['synthetic_media_enabled'] = 1;

$manifest = json_decode(file_get_contents($corpus . '/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
$CFG->forced_plugin_settings['local_rayeshcore']['synthetic_media_hashes'] = implode("\n", array_column($manifest['recordings'], 'sha256'));
$clips = array_column($manifest['recordings'], null, 'id');
$readclip = static function (array $clip) use ($corpus): string {
    $wav = file_get_contents($corpus . '/' . $clip['filename'], length: media_source::MAX_BYTES + 1);
    if ($wav === false || strlen($wav) !== $clip['bytes'] || hash('sha256', $wav) !== $clip['sha256']) {
        throw new RuntimeException('The recording does not match the generated synthetic corpus.');
    }
    return $wav;
};
$clip = $clips['mixed-gradient'];
$wav = $readclip($clip);

$expectdenial = static function (callable $call, string $code): void {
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
$admin = get_admin();
\core\session\manager::set_user($admin);
$generator = \core\test\testing_util::get_data_generator();
$course = $generator->create_course(['shortname' => 'rayesh-media-' . bin2hex(random_bytes(6))]);
$teacher = $generator->create_user();
$otherteacher = $generator->create_user();
$student = $generator->create_user();

try {
    $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
    $generator->enrol_user($otherteacher->id, $course->id, 'editingteacher');
    $generator->enrol_user($student->id, $course->id, 'student');
    $storage = get_file_storage();
    $register = static function (string $filename, string $audio) use ($generator, $storage, $course, $admin, $teacher): stdClass {
        \core\session\manager::set_user($admin);
        $module = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => $filename]);
        $context = context_module::instance($module->cmid);
        $storage->get_file($context->id, 'mod_resource', 'content', 0, '/', $filename)->delete();
        $file = $storage->create_file_from_string([
            'contextid' => $context->id, 'component' => 'mod_resource', 'filearea' => 'content', 'itemid' => 0,
            'filepath' => '/', 'filename' => $filename, 'mimetype' => 'audio/wav', 'sortorder' => 1,
        ], $audio);
        \core\session\manager::set_user($teacher);
        return source_registry::register($course->id, $module->cmid, $file->get_id());
    };

    $source = $register($clip['filename'], $wav);
    $package = artifact_registry::create_package($course->id, 'Synthetic transcription package');
    $submit = static fn(string $key, int $start, int $end): int => course_jobs::enqueue_media(
        $course->id, $source->id, $key, $package->id, 'Synthetic media candidate', 'fa', $start, $end,
    );
    $key = bin2hex(random_bytes(24));
    $expectdenial(static fn() => $submit($key, 0, $clip['durationMs'] + 1), 'processinginvalid');
    $allowlist = $CFG->forced_plugin_settings['local_rayeshcore']['synthetic_media_hashes'];
    $malformedwav = 'INVALID!' . substr($wav, 8);
    $malformed = $register('bad-header.wav', $malformedwav);
    $silence = $register('silent-unapproved.wav', substr($wav, 0, 44) . str_repeat("\x00", strlen($wav) - 44));
    $CFG->forced_plugin_settings['local_rayeshcore']['synthetic_media_hashes'] .= "\n" . hash('sha256', $malformedwav);
    $invalidsubmit = static fn(stdClass $input): int => course_jobs::enqueue_media(
        $course->id, $input->id, bin2hex(random_bytes(24)), $package->id, 'Synthetic input validation', 'fa', 0, 0,
    );
    $expectdenial(static fn() => $invalidsubmit($malformed), 'mediaunsupported');
    $expectdenial(static fn() => $invalidsubmit($silence), 'mediaunapproved');
    $CFG->forced_plugin_settings['local_rayeshcore']['synthetic_media_hashes'] = str_repeat('0', 64);
    $expectdenial(static fn() => $submit($key, 0, 0), 'mediaunapproved');
    $CFG->forced_plugin_settings['local_rayeshcore']['synthetic_media_hashes'] = $allowlist;
    $CFG->forced_plugin_settings['local_rayeshcore']['synthetic_media_enabled'] = 0;
    $expectdenial(static fn() => $submit($key, 0, 0), 'mediaprocessingdisabled');
    $CFG->forced_plugin_settings['local_rayeshcore']['synthetic_media_enabled'] = 1;

    \core\session\manager::set_user($student);
    $expectdenial(static fn() => $submit($key, 0, 0), 'nopermissions');
    \core\session\manager::set_user($teacher);
    $mixedstarted = hrtime(true);
    $fulljob = $submit($key, 0, 0);
    if ($submit($key, 0, 0) !== $fulljob) {
        throw new RuntimeException('A matching retry created a second Moodle media job.');
    }
    $slice = ['startMs' => 1000, 'endMs' => 9000];
    $slicejob = $submit(bin2hex(random_bytes(24)), $slice['startMs'], $slice['endMs']);
    $expectdenial(static fn() => $submit(bin2hex(random_bytes(24)), 0, 0), 'processingquota');
    $owned = course_jobs::list_owned($course->id, $package->id);
    if (($owned[$fulljob]->state ?? null) !== 'pending' || ($owned[$slicejob]->state ?? null) !== 'pending') {
        throw new RuntimeException('The teacher could not see both queued transcription requests.');
    }
    \core\session\manager::set_user($otherteacher);
    if (course_jobs::list_owned($course->id, $package->id)) {
        throw new RuntimeException('Another teacher could see the original teacher’s job history.');
    }

    \core\session\manager::set_user($admin);
    $jobs = [$fulljob, $slicejob];
    $deadline = hrtime(true) + 30_000_000_000;
    do {
        foreach ($jobs as $id) {
            $DB->set_field('local_rayeshcore_jobs', 'nextdispatch', time(), ['id' => $id]);
        }
        course_jobs::run_pending();
        $rows = $DB->get_records_list('local_rayeshcore_jobs', 'id', $jobs);
        $pending = array_filter($rows, static fn(stdClass $job): bool => course_jobs::cancellable($job->state));
        if ($pending) {
            usleep(200_000);
        }
    } while ($pending && hrtime(true) < $deadline);
    $mixedelapsed = (hrtime(true) - $mixedstarted) / 1e9;

    \core\session\manager::set_user($teacher);
    $expected = [
        $fulljob => ['range' => $clip['requestedRange'], 'segments' => $clip['segments'], 'missing' => $clip['missingRanges']],
        $slicejob => ['range' => $slice, 'segments' => [$clip['segments'][1]], 'missing' => [
            ['startMs' => 1000, 'endMs' => 5138], ['startMs' => 8027, 'endMs' => 9000],
        ]],
    ];
    foreach ($expected as $id => $result) {
        $row = $rows[$id];
        if ($row->state !== 'succeeded' || !$row->backendid || !$row->processingorigin || !$row->revisionid) {
            throw new RuntimeException('The detached worker did not produce a saved transcript candidate. State: ' . $row->state);
        }
        $revision = artifact_registry::get_revision($course->id, $row->revisionid);
        $candidate = json_decode($revision->payloadjson, true, flags: JSON_THROW_ON_ERROR);
        if ($candidate['sourceRevisionId'] !== (int) $source->id || $candidate['fingerprint'] !== $clip['sha256']
                || $candidate['durationMs'] !== $clip['durationMs'] || $candidate['requestedRange'] !== $result['range']
                || $candidate['segments'] != $result['segments'] || $candidate['coverage']['missingRanges'] != $result['missing']
                || json_decode($revision->sourcejson, true, flags: JSON_THROW_ON_ERROR) !== [(int) $source->id]
                || $DB->record_exists('local_rayeshcore_publications', ['revisionid' => $revision->id])) {
            throw new RuntimeException('The saved candidate changed exact source, timing, language or coverage, or was published.');
        }
        $remote = processing_client::status($row->backendid, $row->processingorigin);
        if ($remote['workload'] !== 'media' || $remote['result'] != $candidate
                || array_diff(array_keys($remote), ['id', 'courseId', 'workload', 'status', 'attempt', 'result'])) {
            throw new RuntimeException('The status receipt exposed unexpected job data or changed the validated candidate.');
        }
    }
    if (count(course_jobs::list_owned($course->id, $package->id)) !== 2) {
        throw new RuntimeException('An invalid submission was retained as a Moodle job.');
    }

    $persian = $clips['persian-geometry'];
    $persiansource = $register($persian['filename'], $readclip($persian));
    $started = hrtime(true);
    $persianid = course_jobs::enqueue_media(
        $course->id, $persiansource->id, bin2hex(random_bytes(24)), $package->id, 'Persian geometry', 'fa', 0, 0,
    );
    \core\session\manager::set_user($admin);
    do {
        $DB->set_field('local_rayeshcore_jobs', 'nextdispatch', time(), ['id' => $persianid]);
        (new reconcile_media_jobs())->execute();
        $row = $DB->get_record('local_rayeshcore_jobs', ['id' => $persianid], '*', MUST_EXIST);
        if (course_jobs::cancellable($row->state)) {
            usleep(200_000);
        }
    } while (course_jobs::cancellable($row->state) && hrtime(true) - $started < 30_000_000_000);
    $elapsed = (hrtime(true) - $started) / 1e9;
    if ($row->state !== 'succeeded' || !$row->revisionid || $elapsed >= 30 || $mixedelapsed >= 30) {
        throw new RuntimeException('A reviewed recording missed the local terminal-result deadline.');
    }
    \core\session\manager::set_user($teacher);
    $persianrevision = artifact_registry::get_revision($course->id, $row->revisionid);
    $persiancandidate = json_decode($persianrevision->payloadjson, true, flags: JSON_THROW_ON_ERROR);
    if ($persiancandidate['sourceRevisionId'] !== (int) $persiansource->id || $persiancandidate['fingerprint'] !== $persian['sha256']
            || $persiancandidate['segments'] != $persian['segments'] || $persiancandidate['coverage']['missingRanges'] !== []) {
        throw new RuntimeException('The Persian geometry candidate lost exact text, alignment, coverage or provenance.');
    }
    $candidate = processing_client::status($rows[$fulljob]->backendid, $rows[$fulljob]->processingorigin)['result'];
    $segmentcount = $termcount = 0;
    foreach ([[$clip, $candidate], [$persian, $persiancandidate]] as [$recording, $reviewed]) {
        $segmentcount += count($reviewed['segments']);
        foreach ($recording['expectedTerms'] as $term) {
            if (!array_filter($reviewed['segments'], static fn(array $segment): bool => $segment['language'] === $term['language']
                    && str_contains($segment['text'], $term['text']))) {
                throw new RuntimeException('Missing synthetic reference term in ' . $recording['id'] . ': ' . $term['text']);
            }
            $termcount++;
        }
    }
    printf("Corpus: %d/%d exact full segments, %d/%d terms, 0 ms boundary error; mixed full/slice %.2f s, Persian %.2f s.\n",
        $segmentcount, $segmentcount, $termcount, $termcount, $mixedelapsed, $elapsed);

    $validate = static fn(array $result): array => transcript_candidate::validate(
        $result, (int) $source->id, $clip['sha256'], $clip['durationMs'], $clip['requestedRange'],
    );
    $optional = $candidate;
    $optional['segments'][0] += ['confidence' => 0.75, 'speaker' => 'Synthetic narrator'];
    $normalized = $validate($optional)['segments'][0];
    if ($normalized['confidence'] !== 0.75 || $normalized['speaker'] !== 'Synthetic narrator') {
        throw new RuntimeException('Allowed optional transcript metadata was lost.');
    }
    $overlap = $candidate;
    $overlap['segments'][1]['startMs'] = $overlap['segments'][0]['endMs'] - 1;
    $expectdenial(static fn() => $validate($overlap), 'processinginvalid');
    $falsecoverage = $candidate;
    $falsecoverage['coverage']['missingRanges'] = [];
    $expectdenial(static fn() => $validate($falsecoverage), 'processinginvalid');
    $expectdenial(static fn() => $validate(array_replace($candidate, ['sourceRevisionId' => (int) $source->id + 1])),
        'processinginvalid');
    $expectdenial(static fn() => $validate(array_replace($candidate, ['fingerprint' => str_repeat('0', 64)])), 'processinginvalid');
    echo "Moodle and the detached media worker preserved the exact source, segment timing, and partial coverage.\n";

    \core\session\manager::set_user($admin);
    $notes = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => 'scheduler-notes.txt']);
    $notesfile = $storage->get_file(context_module::instance($notes->cmid)->id, 'mod_resource', 'content', 0,
        '/', 'scheduler-notes.txt');
    \core\session\manager::set_user($teacher);
    $notessource = source_registry::register($course->id, $notes->cmid, $notesfile->get_id());
    $resumed = $submit(bin2hex(random_bytes(24)), 0, 0);
    $quizjob = course_jobs::enqueue($course->id, $notessource->id);
    $jobrow = static fn(int $id): stdClass => $DB->get_record('local_rayeshcore_jobs', ['id' => $id], '*', MUST_EXIST);
    $DB->set_field('local_rayeshcore_jobs', 'nextdispatch', time() - MINSECS, ['id' => $resumed]);

    \core\session\manager::set_user($admin);
    $beforemedia = $jobrow($resumed);
    (new reconcile_jobs())->execute();
    $quizreceipt = $jobrow($quizjob);
    if (!$quizreceipt->backendid || $jobrow($resumed) != $beforemedia) {
        throw new RuntimeException('An older due media job was reconciled in the separate quiz task.');
    }

    $DB->set_field('local_rayeshcore_jobs', 'nextdispatch', time(), ['id' => $quizjob]);
    $beforequiz = $jobrow($quizjob);
    $afteroutage = null;
    $CFG->forced_plugin_settings['local_rayeshcore']['processing_endpoint'] = '';
    try {
        (new reconcile_media_jobs())->execute();
        $afteroutage = $jobrow($resumed);
        if ($afteroutage->state !== 'pending' || $afteroutage->backendid !== null || (int) $afteroutage->dispatchtries < 1
                || $afteroutage->nextdispatch <= time() || $jobrow($quizjob) != $beforequiz) {
            throw new RuntimeException('A media outage did not stay confined to the separate media task.');
        }
    } finally {
        $CFG->forced_plugin_settings['local_rayeshcore']['processing_endpoint'] = $endpoint;
    }
    (new reconcile_media_jobs())->execute();
    if ($jobrow($resumed) != $afteroutage) {
        throw new RuntimeException('The media task did not honour its saved retry schedule.');
    }
    $deadline = hrtime(true) + 10_000_000_000;
    do {
        $DB->set_field('local_rayeshcore_jobs', 'nextdispatch', time(), ['id' => $resumed]);
        (new reconcile_media_jobs())->execute();
        $result = $jobrow($resumed);
        if (course_jobs::cancellable($result->state)) {
            usleep(200_000);
        }
    } while (course_jobs::cancellable($result->state) && hrtime(true) < $deadline);
    if ($result->state !== 'succeeded' || !$result->revisionid || $result->requestkey !== $afteroutage->requestkey
            || $jobrow($quizjob) != $beforequiz) {
        throw new RuntimeException('The media task did not resume the same request independently.');
    }

    \core\session\manager::set_user($teacher);
    $canceljob = $submit(bin2hex(random_bytes(24)), 0, 0);
    course_jobs::request_cancellation($course->id, $canceljob);
    \core\session\manager::set_user($admin);
    (new reconcile_jobs())->execute();
    if ($jobrow($canceljob)->state !== 'cancelpending') {
        throw new RuntimeException('The quiz task consumed a pending media cancellation.');
    }
    (new reconcile_media_jobs())->execute();
    if ($jobrow($canceljob)->state !== 'cancelled' || $jobrow($canceljob)->backendid !== null) {
        throw new RuntimeException('An undispatched media job created a worker job while being cancelled.');
    }
    echo "Separate Moodle tasks isolated quiz and media backoff, resumption, and cancellation.\n";
} finally {
    \core\session\manager::set_user($admin);
    $cleanupfailed = false;
    foreach ($DB->get_records('local_rayeshcore_jobs', ['courseid' => $course->id]) as $job) {
        if (preg_match('/\A[\da-f-]{36}\z/', $job->processingorigin ?? '')) {
            try {
                processing_client::erase_submission($job->requestkey, $job->processingorigin);
            } catch (moodle_exception) {
                $cleanupfailed = true;
            }
        }
    }
    $DB->delete_records('local_rayeshcore_jobs', ['courseid' => $course->id]);
    $DB->delete_records_select('local_rayeshcore_source_links',
        'sourceid IN (SELECT id FROM {local_rayeshcore_source_revs} WHERE courseid = ?)', [$course->id]);
    foreach ($DB->get_fieldset_select('local_rayeshcore_packages', 'id', 'courseid = ?', [$course->id]) as $packageid) {
        $ids = $DB->get_fieldset_select('local_rayeshcore_artifacts', 'id', 'packageid = ?', [$packageid]);
        $DB->delete_records_list('local_rayeshcore_artifact_revs', 'artifactid', $ids);
        $DB->delete_records('local_rayeshcore_artifacts', ['packageid' => $packageid]);
    }
    $DB->delete_records('local_rayeshcore_packages', ['courseid' => $course->id]);
    $DB->delete_records('local_rayeshcore_source_revs', ['courseid' => $course->id]);
    delete_course($course, false);
    foreach ([$teacher, $otherteacher, $student] as $user) {
        delete_user($user);
    }
    if ($cleanupfailed) {
        throw new RuntimeException('Could not erase synthetic job receipts from the isolated processing environment.');
    }
}
