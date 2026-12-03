<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\artifact_registry;
use local_rayeshcore\course_jobs;
use local_rayeshcore\processing_client;
use local_rayeshcore\source_registry;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');

$runid = getenv('RAYESH_FIXTURE_PILOT_RUN');
$endpoint = getenv('RAYESH_FIXTURE_PROCESSING_URL');
$secret = getenv('RAYESH_FIXTURE_PROCESSING_SECRET');
if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD') || !$runid || !preg_match('/\A[a-f0-9]{32}\z/', $runid)
        || !$secret || !$endpoint || parse_url($endpoint, PHP_URL_HOST) !== 'host.docker.internal'
        || parse_url($endpoint, PHP_URL_PORT) !== 18445 || parse_url($endpoint, PHP_URL_SCHEME) !== 'https') {
    throw new RuntimeException('Run only in the isolated Moodle and PostgreSQL workload fixture on the separate TLS port.');
}

// Permit only the synthetic bridge in this process and retain Moodle's TLS peer verification.
$host = gethostbyname('host.docker.internal');
if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
    throw new RuntimeException('The local processing test bridge did not resolve.');
}
$octets = explode('.', $host);
$cidr = $octets[0] . '.' . $octets[1] . '.0.0/16';
$CFG->curlsecurityblockedhosts = implode("\n", array_diff(explode("\n", $CFG->curlsecurityblockedhosts ?? ''), [$cidr]));
$CFG->curlsecurityallowedport .= "\n18445";
$CFG->forced_plugin_settings['local_rayeshcore']['processing_endpoint'] = $endpoint;
$CFG->forced_plugin_settings['local_rayeshcore']['processing_secret'] = $secret;

$sync = sys_get_temp_dir() . '/rayesh-pilot-' . $runid;
if (!mkdir($sync, 0700)) {
    throw new RuntimeException('Could not create the isolated drill checkpoint directory.');
}

/** Fail with the violated invariant without including responses or credentials. */
function verify_pilot(bool $condition, string $failure): void {
    if (!$condition) {
        throw new RuntimeException($failure);
    }
}

/** Coordinate an actual process outage and recovery with a bounded host checkpoint. */
function await_pilot_checkpoint(string $sync, string $completed, string $waitfor): void {
    echo "PILOT_CHECKPOINT=$completed\n";
    flush();
    $target = "$sync/$waitfor";
    $deadline = hrtime(true) + 60_000_000_000;
    do {
        clearstatcache(true, $target);
        if (is_file($target)) {
            return;
        }
        usleep(100000);
    } while (hrtime(true) < $deadline);
    throw new RuntimeException('Timed out waiting for the host to advance the process drill.');
}

/** Summarize observed terminal timings by nearest-rank percentiles. */
function pilot_timings(array $milliseconds): array {
    sort($milliseconds);
    $count = count($milliseconds);
    return ['min' => $milliseconds[0], 'p50' => $milliseconds[(int) ceil($count * 0.50) - 1],
        'p95' => $milliseconds[(int) ceil($count * 0.95) - 1], 'max' => $milliseconds[$count - 1]];
}

/** Use the native reconciliation task only when its due work belongs to this synthetic run. */
function reconcile_pilot_jobs(array $jobids): void {
    global $DB;

    [$included, $parameters] = $DB->get_in_or_equal($jobids, SQL_PARAMS_NAMED, 'pilotjob', false);
    $foreign = $DB->record_exists_select('local_rayeshcore_jobs',
        "id $included AND nextdispatch <= :now AND state IN ('pending', 'queued', 'running', 'cancelpending', 'sourcecancelpending')",
        $parameters + ['now' => time()],
    );
    verify_pilot(!$foreign, 'The pilot requires an isolated Moodle fixture without unrelated due jobs.');
    course_jobs::run_pending();
}

$generator = \core\test\testing_util::get_data_generator();
$admin = get_admin();
\core\session\manager::set_user($admin);
$courses = $teachers = $sources = $jobs = $payloadbytes = [];
$started = hrtime(true);
$elapsed = static fn(int $start): int => (int) round((hrtime(true) - $start) / 1_000_000);
try {
    $health = processing_client::operations();
    verify_pilot($health['enabledWorkloads'] === ['quiz'] && $health['workloads'][0]['admitted24h'] === 0,
        'The pilot requires a fresh installation namespace with only the synthetic quiz workload enabled.');
    foreach ([8, 32, 96] as $index => $paragraphs) {
        \core\session\manager::set_user($admin);
        $course = $generator->create_course(['shortname' => 'rayesh-pilot-' . substr($runid, 0, 12) . '-' . $index]);
        $courses[] = $course;
        $teacher = $generator->create_user(['username' => 'rayesh-pilot-teacher-' . substr($runid, 0, 12) . '-' . $index]);
        $teachers[$course->id] = $teacher;
        $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
        $text = '';
        for ($paragraph = 1; $paragraph <= $paragraphs; $paragraph++) {
            $text .= "Observation $paragraph: A liquid takes the shape of the container that holds it.\n";
            $text .= "مشاهدهٔ $paragraph: مایع شکل ظرفی را می‌گیرد که در آن قرار دارد.\n";
        }
        $draftitemid = file_get_unused_draft_itemid();
        $file = get_file_storage()->create_file_from_string([
            'contextid' => context_user::instance($admin->id)->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $draftitemid, 'filename' => 'synthetic-notes.txt', 'filepath' => '/',
        ], $text);
        try {
            $resource = $generator->create_module('resource', ['course' => $course->id, 'files' => $draftitemid]);
        } finally {
            $file->delete();
        }
        $resourcefile = get_file_storage()->get_file(
            context_module::instance($resource->cmid)->id, 'mod_resource', 'content', 0, '/', 'synthetic-notes.txt',
        );
        \core\session\manager::set_user($teacher);
        $source = source_registry::register($course->id, $resource->cmid, $resourcefile->get_id());
        $sources[$course->id] = $source;
        $payloadbytes[] = strlen($text);
        $package = artifact_registry::create_package($course->id, 'Synthetic pilot assessments');
        for ($sample = 0; $sample < 8; $sample++) {
            $configuration = ['title' => 'Synthetic draft ' . ($sample + 1), 'language' => $sample % 2 ? 'fa' : 'en',
                'count' => 4, 'types' => ['truefalse', 'essay']];
            $key = bin2hex(random_bytes(24));
            $id = course_jobs::enqueue($course->id, $source->id, $key, $package->id, $configuration);
            $jobs[$id] = ['courseid' => $course->id, 'enqueued' => hrtime(true), 'language' => $configuration['language']];
        }
        if ($index === 0) {
            try {
                course_jobs::enqueue($course->id, $source->id, null, $package->id, $configuration);
                throw new RuntimeException('Moodle admitted a ninth active job in one synthetic course.');
            } catch (moodle_exception $exception) {
                if ($exception->errorcode !== 'processingquota') {
                    throw $exception;
                }
            }
        }
    }

    \core\session\manager::set_user($admin);
    $queueing = hrtime(true);
    // The production task claims up to twenty Moodle jobs at a time.
    reconcile_pilot_jobs(array_keys($jobs));
    reconcile_pilot_jobs(array_keys($jobs));
    $queued = $DB->get_records_list('local_rayeshcore_jobs', 'id', array_keys($jobs));
    $queuedmilliseconds = $elapsed($queueing);
    $queueobserved = hrtime(true);
    verify_pilot(count($queued) === 24, 'A synthetic Moodle job was missing before the outage drill.');
    foreach ($queued as $row) {
        verify_pilot($row->state === 'queued' && $row->backendid && $row->processingorigin,
            'Jobs must be acknowledged by the API and queued before the worker starts.');
    }
    $before = processing_client::operations()['workloads'][0];
    verify_pilot($before['queued'] === 24 && $before['running'] === 0 && $before['admitted24h'] === 24,
        'Pre-outage processing counts do not match the admitted workload.');

    $sample = reset($queued);
    await_pilot_checkpoint($sync, 'queue-filled', 'api-stopped');
    $outagestart = hrtime(true);
    foreach ($queued as $row) {
        $DB->set_field('local_rayeshcore_jobs', 'nextdispatch', time() + HOURSECS, ['id' => $row->id]);
    }
    $DB->set_field('local_rayeshcore_jobs', 'nextdispatch', time(), ['id' => $sample->id]);
    reconcile_pilot_jobs(array_keys($jobs));
    $outage = $DB->get_record('local_rayeshcore_jobs', ['id' => $sample->id], '*', MUST_EXIST);
    verify_pilot($outage->state === 'queued' && $outage->backendid === $sample->backendid
        && $outage->processingorigin === $sample->processingorigin && (int) $outage->dispatchtries === 1,
        'An unavailable API failed to leave the existing Moodle job durably queued for retry.');
    $outagemilliseconds = $elapsed($outagestart);

    await_pilot_checkpoint($sync, 'outage-observed', 'api-restarted');
    verify_pilot(processing_client::installation_id() === $sample->processingorigin,
        'The restarted API did not preserve the original installation identity.');
    $source = $sources[$sample->courseid];
    $config = json_decode($sample->configuration, true, flags: JSON_THROW_ON_ERROR);
    \core\session\manager::set_user($teachers[$sample->courseid]);
    $file = source_registry::resolve($sample->courseid, $source->id);
    \core\session\manager::set_user($admin);
    $intent = ['kind' => 'quiz_draft', 'sourceRevisionId' => (int) $source->id,
        'fingerprint' => $source->fingerprint, 'text' => $file->get_content()]
        + array_intersect_key($config, array_flip(['language', 'count', 'types', 'objective', 'variant']));
    $retry = processing_client::submit($sample->courseid, 'quiz', $intent, $sample->requestkey, $sample->processingorigin);
    $restarted = processing_client::operations()['workloads'][0];
    verify_pilot($retry['id'] === $sample->backendid && $retry['status'] === 'queued'
        && $restarted['admitted24h'] === 24 && $restarted['queued'] === 24,
        'Exact replay against the restarted API changed the original job identity or quota count.');
    $recoverymilliseconds = $elapsed($outagestart);

    await_pilot_checkpoint($sync, 'restart-verified', 'worker-start');
    $queueholdmilliseconds = $elapsed($queueobserved);
    $drainstart = hrtime(true);
    $pending = $queued;
    $terminals = $journeys = [];
    $deadline = $drainstart + 30_000_000_000;
    do {
        foreach ($pending as $row) {
            $DB->set_field('local_rayeshcore_jobs', 'nextdispatch', time(), ['id' => $row->id]);
        }
        reconcile_pilot_jobs(array_keys($jobs));
        foreach ($DB->get_records_list('local_rayeshcore_jobs', 'id', array_keys($pending)) as $row) {
            if (!course_jobs::cancellable($row->state)) {
                verify_pilot($row->state === 'succeeded' && $row->revisionid && $row->backendid === $queued[$row->id]->backendid,
                    'A Moodle job failed, had a missing Artifact Revision or changed backend identity during drain.');
                $terminals[] = $elapsed($drainstart);
                $journeys[] = $elapsed($jobs[$row->id]['enqueued']);
                unset($pending[$row->id]);
            }
        }
        if ($pending) {
            usleep(100000);
        }
    } while ($pending && hrtime(true) < $deadline);
    verify_pilot(!$pending && count($terminals) === 24, 'The paused synthetic queue did not drain within the test deadline.');
    $drainmilliseconds = $elapsed($drainstart);

    $successes = [];
    foreach ($courses as $course) {
        $coursehealth = processing_client::operations($course->id)['workloads'][0];
        verify_pilot($coursehealth['admitted24h'] === 8 && $coursehealth['succeeded24h'] === 8
            && $coursehealth['queued'] === 0 && $coursehealth['running'] === 0,
            'A course did not finish its eight separately scoped processing jobs.');
        $successes[] = $coursehealth['succeeded24h'];
    }
    $after = processing_client::operations()['workloads'][0];
    verify_pilot($after['queued'] === 0 && $after['running'] === 0 && $after['awaitingRetry'] === 0
        && $after['expiredLeases'] === 0 && $after['failed24h'] === 0 && $after['attempts24h'] === 24
        && $after['succeeded24h'] === 24, 'The processing queue did not reach a healthy terminal snapshot.');
    echo 'PILOT_METRICS=' . json_encode([
        'courses' => count($courses), 'draftsPerCourse' => $successes,
        'languages' => array_count_values(array_column($jobs, 'language')),
        'questionsPerDraft' => 4, 'sourceBytes' => $payloadbytes, 'admittedRequestBytes' => $after['inputBytes24h'],
        'ninthActiveCourseJobRejected' => true, 'queueBeforeOutage' => $before['queued'],
        'queueAfterApiRestart' => $restarted['queued'],
        'queueAfterWorkerDrain' => $after['queued'],
        'totalAttempts' => $after['attempts24h'], 'failed' => $after['failed24h'], 'expiredLeases' => $after['expiredLeases'],
        'retryBacklog' => $after['awaitingRetry'], 'oldestQueuedSecondsAfterRestart' => $restarted['oldestQueuedSeconds'],
        'sameInstallationAfterRestart' => true, 'sameReceiptAfterExactRetry' => true,
        'reconcileDuringOutageMs' => $outagemilliseconds,
        'outageThroughVerifiedRecoveryMs' => $recoverymilliseconds, 'dispatchToQueuedMs' => $queuedmilliseconds,
        'workerDrainMs' => $drainmilliseconds, 'drainStartToMoodleTerminalMs' => pilot_timings($terminals),
        'enqueueToMoodleTerminalMs' => pilot_timings($journeys), 'queueHoldAndOutageMs' => $queueholdmilliseconds,
        'totalScenarioMs' => $elapsed($started), 'moodlePollIntervalMs' => 100, 'workerDrainDeadlineMs' => 30000,
    ], JSON_THROW_ON_ERROR) . "\n";
} finally {
    \core\session\manager::set_user($admin);
    foreach ($courses as $course) {
        $DB->delete_records('local_rayeshcore_jobs', ['courseid' => $course->id]);
        $packageids = $DB->get_fieldset_select('local_rayeshcore_packages', 'id', 'courseid = ?', [$course->id]);
        foreach ($packageids as $packageid) {
            $artifactids = $DB->get_fieldset_select('local_rayeshcore_artifacts', 'id', 'packageid = ?', [$packageid]);
            foreach ($artifactids as $artifactid) {
                $revisionids = $DB->get_fieldset_select('local_rayeshcore_artifact_revs', 'id', 'artifactid = ?', [$artifactid]);
                $DB->delete_records_list('local_rayeshcore_source_links', 'revisionid', $revisionids);
                $DB->delete_records('local_rayeshcore_artifact_revs', ['artifactid' => $artifactid]);
            }
            $DB->delete_records('local_rayeshcore_artifacts', ['packageid' => $packageid]);
        }
        $DB->delete_records('local_rayeshcore_packages', ['courseid' => $course->id]);
        $DB->delete_records('local_rayeshcore_source_revs', ['courseid' => $course->id]);
        delete_course($course, false);
    }
    foreach ($teachers as $teacher) {
        delete_user($teacher);
    }
    foreach (['api-stopped', 'api-restarted', 'worker-start'] as $signal) {
        $path = "$sync/$signal";
        if (is_file($path)) {
            unlink($path);
        }
    }
    rmdir($sync);
}
