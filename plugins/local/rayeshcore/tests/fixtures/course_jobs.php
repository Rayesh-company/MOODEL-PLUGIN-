<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');

if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    throw new RuntimeException('Run this fixture only in the isolated Rayesh qualification instance.');
}

$endpoint = getenv('RAYESH_FIXTURE_PROCESSING_URL');
$token = getenv('RAYESH_FIXTURE_PROCESSING_SECRET');
if (!$endpoint || !$token || parse_url($endpoint, PHP_URL_HOST) !== 'host.docker.internal') {
    throw new RuntimeException('Provide the isolated HTTPS processing fixture endpoint and installation credential.');
}

// Use process-only overrides for the synthetic bridge. Other Moodle requests keep their security settings.
$CFG->forced_plugin_settings['local_rayeshcore']['processing_endpoint'] = $endpoint;
$CFG->forced_plugin_settings['local_rayeshcore']['processing_secret'] = $token;
$host = gethostbyname('host.docker.internal');
if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
    throw new RuntimeException('The local processing test bridge did not resolve.');
}
$octets = explode('.', $host);
$fixturecidr = $octets[0] . '.' . $octets[1] . '.0.0/16';
$CFG->curlsecurityblockedhosts = implode("\n", array_diff(explode("\n", $CFG->curlsecurityblockedhosts ?? ''), [$fixturecidr]));
$CFG->curlsecurityallowedport .= "\n" . parse_url($endpoint, PHP_URL_PORT);

$generator = \core\test\testing_util::get_data_generator();
$admin = get_admin();
\core\session\manager::set_user($admin);
$suffix = bin2hex(random_bytes(5));
$course = $generator->create_course(['shortname' => 'rayesh-job-' . $suffix]);
$author = $generator->create_user(['username' => 'rayesh-job-author-' . $suffix]);
$other = $generator->create_user(['username' => 'rayesh-job-other-' . $suffix]);
$generator->enrol_user($author->id, $course->id, 'editingteacher');
$generator->enrol_user($other->id, $course->id, 'editingteacher');

try {
    $module = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => 'fixture.txt']);
    $context = \context_module::instance($module->cmid);
    $file = get_file_storage()->get_file($context->id, 'mod_resource', 'content', 0, '/', 'fixture.txt');
    \core\session\manager::set_user($author);
    $source = \local_rayeshcore\source_registry::register($course->id, $module->cmid, $file->get_id());
    $submission = bin2hex(random_bytes(24));
    $jobid = \local_rayeshcore\course_jobs::enqueue($course->id, $source->id, $submission);
    if (\local_rayeshcore\course_jobs::enqueue($course->id, $source->id, $submission) !== $jobid) {
        throw new RuntimeException('An identical form submission created a second Moodle job.');
    }
    \core\session\manager::set_user($other);
    if (\local_rayeshcore\course_jobs::list_owned($course->id)) {
        throw new RuntimeException('Another teacher could see the job.');
    }

    \core\session\manager::set_user($admin);
    $job = null;
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $DB->set_field('local_rayeshcore_jobs', 'nextdispatch', time(), ['id' => $jobid]);
        \local_rayeshcore\course_jobs::run_pending();
        $job = $DB->get_record('local_rayeshcore_jobs', ['id' => $jobid], '*', MUST_EXIST);
        if (!in_array($job->state, ['pending', 'queued', 'running'], true)) {
            break;
        }
        usleep(250000);
    }
    if ($job->state !== 'succeeded' || $job->backendid === null) {
        throw new RuntimeException('The scheduled reconciliation did not validate the backend result. State: ' . $job->state);
    }
    \core\session\manager::set_user($author);
    $history = \local_rayeshcore\course_jobs::list_owned($course->id);
    if (($history[$jobid]->state ?? null) !== 'succeeded') {
        throw new RuntimeException('The author did not see the saved job result.');
    }
    if (getenv('RAYESH_FIXTURE_TEST_CANCELLATION') === '1') {
        $lostid = \local_rayeshcore\course_jobs::enqueue($course->id, $source->id);
        $lost = $DB->get_record('local_rayeshcore_jobs', ['id' => $lostid], '*', MUST_EXIST);
        $committed = \local_rayeshcore\processing_client::submit($course->id, 'quiz', [
            'kind' => 'quiz_probe',
            'sourceRevisionId' => (int) $source->id,
            'fingerprint' => $source->fingerprint,
            'text' => $file->get_content(),
        ], $lost->requestkey);
        \local_rayeshcore\course_jobs::request_cancellation($course->id, $lostid);
        $cancelid = \local_rayeshcore\course_jobs::enqueue($course->id, $source->id);
        \core\session\manager::set_user($other);
        try {
            \local_rayeshcore\course_jobs::request_cancellation($course->id, $cancelid);
            throw new RuntimeException('Another teacher could request cancellation.');
        } catch (\moodle_exception $exception) {
            if ($exception->errorcode !== 'processingnotfound') {
                throw $exception;
            }
        }
        \core\session\manager::set_user($author);
        \local_rayeshcore\course_jobs::request_cancellation($course->id, $cancelid);
        \local_rayeshcore\course_jobs::request_cancellation($course->id, $cancelid);
        \core\session\manager::set_user($admin);
        \local_rayeshcore\course_jobs::run_pending();
        $cancelled = $DB->get_record('local_rayeshcore_jobs', ['id' => $cancelid], '*', MUST_EXIST);
        if ($cancelled->state !== 'cancelled' || $cancelled->backendid !== null) {
            throw new RuntimeException('The recorded cancellation did not prevent undispatched work.');
        }
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $loss = $DB->get_record('local_rayeshcore_jobs', ['id' => $lostid], '*', MUST_EXIST);
            if (in_array($loss->state, ['succeeded', 'cancelled'], true)) {
                break;
            }
            $DB->set_field('local_rayeshcore_jobs', 'nextdispatch', time(), ['id' => $lostid]);
            \local_rayeshcore\course_jobs::run_pending();
            usleep(250000);
        }
        if ($loss->backendid !== $committed['id'] || !in_array($loss->state, ['cancelled', 'succeeded'], true)) {
            throw new RuntimeException('Lost-receipt reconciliation did not preserve the committed job identity.');
        }
    }
    if (getenv('RAYESH_FIXTURE_TEST_DRAFT') === '1') {
        $waitforjob = static function (int $id) use ($DB, $admin): stdClass {
            \core\session\manager::set_user($admin);
            for ($attempt = 0; $attempt < 20; $attempt++) {
                $DB->set_field('local_rayeshcore_jobs', 'nextdispatch', time(), ['id' => $id]);
                \local_rayeshcore\course_jobs::run_pending();
                $job = $DB->get_record('local_rayeshcore_jobs', ['id' => $id], '*', MUST_EXIST);
                if (!\local_rayeshcore\course_jobs::cancellable($job->state)) {
                    return $job;
                }
                usleep(250000);
            }
            throw new RuntimeException('Draft job did not reach a terminal state.');
        };
        \core\session\manager::set_user($author);
        $package = \local_rayeshcore\artifact_registry::create_package($course->id, 'Synthetic processing package');
        $draftid = \local_rayeshcore\course_jobs::enqueue($course->id, $source->id, null, $package->id, [
            'title' => 'Synthetic draft',
            'language' => 'en',
            'count' => 1,
            'types' => ['truefalse'],
        ]);
        $draftjob = $waitforjob($draftid);
        if ($draftjob->state !== 'succeeded' || !$draftjob->revisionid) {
            throw new RuntimeException('The worker candidate was not saved as a draft. State: ' . $draftjob->state);
        }
        \local_rayeshcore\course_jobs::run_pending();
        \core\session\manager::set_user($author);
        $revision = \local_rayeshcore\artifact_registry::get_revision($course->id, $draftjob->revisionid);
        $draft = json_decode($revision->payloadjson, true, flags: JSON_THROW_ON_ERROR);
        if ($draft['kind'] !== 'quiz_draft' || $draft['sourceRevisionId'] !== (int) $source->id
                || count($draft['questions']) !== 1 || $draft['questions'][0]['qtype'] !== 'truefalse'
                || !str_contains($file->get_content(), $draft['questions'][0]['evidence']['quote'])
                || $DB->count_records('local_rayeshcore_artifact_revs', ['artifactid' => $revision->artifactid]) !== 1
                || $DB->record_exists('local_rayeshcore_approvals', ['revisionid' => $revision->id])) {
            throw new RuntimeException('The durable draft lost provenance or was duplicated or approved.');
        }
        $regenerateid = \local_rayeshcore\course_jobs::enqueue_regeneration(
            $course->id, $revision->id, 0, bin2hex(random_bytes(24)),
        );
        $fields = array_map(static fn(array $field): string => $field['value'],
            \local_rayeshcore\draft_editor::fields($draft['questions'][0]));
        $fields['questiontext'] = 'Teacher clarification preserved during worker reconciliation.';
        $edited = \local_rayeshcore\draft_editor::edit_question($course->id, $revision->id, 0, $fields);
        $stale = $waitforjob($regenerateid);
        if ($stale->state !== 'stale' || $stale->revisionid !== null) {
            throw new RuntimeException('Regeneration accepted a result after the base revision changed.');
        }
        \core\session\manager::set_user($author);
        $updated = \local_rayeshcore\draft_editor::read($course->id, $edited->id)['draft'];
        if ($updated['questions'][0]['questiontext'] !== $fields['questiontext']
                || $DB->count_records('local_rayeshcore_artifact_revs', ['artifactid' => $revision->artifactid]) !== 2) {
            throw new RuntimeException('Stale regeneration changed the teacher’s saved revision.');
        }
        $regenerateid = \local_rayeshcore\course_jobs::enqueue_regeneration(
            $course->id, $edited->id, 0, bin2hex(random_bytes(24)),
        );
        $regenerated = $waitforjob($regenerateid);
        if ($regenerated->state !== 'succeeded' || !$regenerated->revisionid
                || $DB->count_records('local_rayeshcore_artifact_revs', ['artifactid' => $revision->artifactid]) !== 3) {
            throw new RuntimeException('Regeneration did not produce the next immutable revision.');
        }
    }
    if (getenv('RAYESH_FIXTURE_TEST_SOURCE_WITHDRAWAL') === '1') {
        \core\session\manager::set_user($author);
        $withdrawing = \local_rayeshcore\artifact_registry::create_package($course->id, 'Withdrawn source package');
        $lostid = \local_rayeshcore\course_jobs::enqueue($course->id, $source->id, null, $withdrawing->id, [
            'title' => 'Draft for a withdrawn source', 'language' => 'en', 'count' => 1, 'types' => ['truefalse'],
        ]);
        $lost = $DB->get_record('local_rayeshcore_jobs', ['id' => $lostid], '*', MUST_EXIST);
        $configuration = json_decode($lost->configuration, true, flags: JSON_THROW_ON_ERROR);
        $remote = \local_rayeshcore\processing_client::submit($course->id, 'quiz', [
            'kind' => 'quiz_draft',
            'sourceRevisionId' => (int) $source->id,
            'fingerprint' => $source->fingerprint,
            'text' => $file->get_content(),
        ] + array_intersect_key($configuration, array_flip(['language', 'count', 'types', 'objective', 'variant'])),
            $lost->requestkey);
        for ($poll = 0; $poll < 20 && $remote['status'] !== 'succeeded'; $poll++) {
            usleep(250000);
            $remote = \local_rayeshcore\processing_client::status($remote['id']);
        }
        if ($remote['status'] !== 'succeeded') {
            throw new RuntimeException('The detached worker did not finish the pending draft before source withdrawal.');
        }
        $file->delete();
        \core\session\manager::set_user($admin);
        \local_rayeshcore\course_jobs::run_pending();
        $queued = $DB->get_record('local_rayeshcore_jobs', ['id' => $lostid], '*', MUST_EXIST);
        if ($queued->state !== 'sourcecancelpending' || $queued->backendid !== null) {
            throw new RuntimeException('An inaccessible source did not durably schedule cancellation of the lost receipt.');
        }
        \local_rayeshcore\course_jobs::run_pending();
        $disabled = $DB->get_record('local_rayeshcore_jobs', ['id' => $lostid], '*', MUST_EXIST);
        if ($disabled->state !== 'sourceunavailable' || $disabled->revisionid !== null
                || $DB->record_exists('local_rayeshcore_artifacts', ['packageid' => $withdrawing->id])) {
            throw new RuntimeException('Source withdrawal kept inactive work live or accepted its late completion.');
        }
    }
    if (getenv('RAYESH_FIXTURE_TEST_ERASURE') === '1') {
        \core\session\manager::set_user($author);
        // Use the active fixture Source only when the earlier withdrawal scenario did not delete it.
        if (getenv('RAYESH_FIXTURE_TEST_SOURCE_WITHDRAWAL') !== '1') {
            $unboundid = \local_rayeshcore\course_jobs::enqueue($course->id, $source->id);
            $DB->set_field('local_rayeshcore_jobs', 'processingorigin', null, ['id' => $unboundid]);
            \local_rayeshcore\course_jobs::run_pending();
            if ($DB->get_field('local_rayeshcore_jobs', 'state', ['id' => $unboundid], MUST_EXIST) !== 'originunresolved') {
                throw new RuntimeException('An unbound pre-upgrade job was allowed to dispatch.');
            }
        }
        $table = 'local_rayeshcore_erasure';
        $key = bin2hex(random_bytes(24));
        $remote = \local_rayeshcore\processing_client::submit($course->id, 'quiz', [
            'kind' => 'quiz_probe', 'sourceRevisionId' => (int) $source->id,
            'fingerprint' => hash('sha256', 'Erase this synthetic processing copy.'),
            'text' => 'Erase this synthetic processing copy.',
        ], $key);
        $origin = \local_rayeshcore\processing_client::installation_id();
        \local_rayeshcore\privacy\processing_erasure::enqueue((object) ['requestkey' => $key, 'processingorigin' => $origin]);
        $row = $DB->get_record($table, ['requestkey' => $key], '*', MUST_EXIST);
        $CFG->forced_plugin_settings['local_rayeshcore']['processing_endpoint'] = '';
        try {
            \local_rayeshcore\privacy\processing_erasure::run_pending();
            $retry = $DB->get_record($table, ['id' => $row->id], '*', MUST_EXIST);
            if ((int) $retry->attempts !== 1 || (int) $retry->nextattempt <= time() || $retry->timecompleted !== null) {
                throw new RuntimeException('An unavailable service did not leave durable retry evidence.');
            }
        } finally {
            $CFG->forced_plugin_settings['local_rayeshcore']['processing_endpoint'] = $endpoint;
        }
        $DB->update_record($table, (object) ['id' => $row->id, 'nextattempt' => time(),
            'processingorigin' => '00000000-0000-0000-0000-000000000001']);
        \local_rayeshcore\privacy\processing_erasure::run_pending();
        $mismatch = $DB->get_record($table, ['id' => $row->id], '*', MUST_EXIST);
        if ($mismatch->requestkey !== $key || (int) $mismatch->attempts !== 2 || $mismatch->timecompleted !== null) {
            throw new RuntimeException('An unrelated installation must not acknowledge processing erasure.');
        }
        \local_rayeshcore\processing_client::status($remote['id']);
        $DB->set_field($table, 'processingorigin', $origin, ['id' => $row->id]);
        $DB->set_field($table, 'nextattempt', time(), ['id' => $row->id]);
        \local_rayeshcore\privacy\processing_erasure::run_pending();
        $complete = $DB->get_record($table, ['id' => $row->id], '*', MUST_EXIST);
        if ($complete->requestkey !== null || $complete->processingorigin !== null || !$complete->timecompleted) {
            throw new RuntimeException('The service did not acknowledge cleanup and clear the opaque submission key.');
        }
        try {
            \local_rayeshcore\processing_client::status($remote['id']);
            throw new RuntimeException('The backend still returns the erased job.');
        } catch (moodle_exception $exception) {
            if ($exception->errorcode !== 'processingnotfound') {
                throw $exception;
            }
        } finally {
            $DB->delete_records($table, ['id' => $row->id]);
        }
    }
    echo "Moodle and PostgreSQL processing fixture passed.\n";
} finally {
    \core\session\manager::set_user($admin);
    $DB->delete_records('local_rayeshcore_jobs', ['courseid' => $course->id]);
    $packageids = $DB->get_fieldset_select('local_rayeshcore_packages', 'id', 'courseid = ?', [$course->id]);
    foreach ($packageids as $packageid) {
        $artifactids = $DB->get_fieldset_select('local_rayeshcore_artifacts', 'id', 'packageid = ?', [$packageid]);
        $DB->delete_records_list('local_rayeshcore_artifact_revs', 'artifactid', $artifactids);
        $DB->delete_records('local_rayeshcore_artifacts', ['packageid' => $packageid]);
    }
    $DB->delete_records('local_rayeshcore_packages', ['courseid' => $course->id]);
    $DB->delete_records_select('local_rayeshcore_source_links',
        'sourceid IN (SELECT id FROM {local_rayeshcore_source_revs} WHERE courseid = ?)', [$course->id]);
    $DB->delete_records('local_rayeshcore_source_revs', ['courseid' => $course->id]);
    delete_course($course, false);
    delete_user($author);
    delete_user($other);
}
