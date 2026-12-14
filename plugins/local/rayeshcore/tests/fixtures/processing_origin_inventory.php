<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\operator_reports;
use local_rayeshcore\privacy\processing_erasure;
use local_rayeshcore\source_registry;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');

if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-origin-fixture'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    throw new RuntimeException('Run this fixture only in the isolated origin inventory instance.');
}

$assert = static function (bool $valid, string $message): void {
    if (!$valid) {
        throw new RuntimeException($message);
    }
};

$generator = \core\test\testing_util::get_data_generator();
$admin = get_admin();
\core\session\manager::set_user($admin);
$system = context_system::instance();
$teacher = $generator->create_user();
$operator = $generator->create_user();
$role = create_role('Synthetic system reports', 'originfixture' . bin2hex(random_bytes(5)), '');
assign_capability('moodle/site:viewreports', CAP_ALLOW, $role, $system->id);
role_assign($role, $operator->id, $system->id);
$courses = [];
$erasures = [];
$needles = [];
$now = time();
$origin = '00000000-0000-4000-8000-000000000001';
$configuration = '{"fixture":"private configuration marker"}';

try {
    $baseline = operator_reports::local_health();
    $jobsets = [
        [[null, 'originunresolved'], [null, 'cancelled'], [$origin, 'running'], [processing_erasure::NOT_DISPATCHED, 'pending']],
        [[null, 'running']],
    ];
    foreach ($jobsets as $jobs) {
        $course = $generator->create_course();
        $courses[] = $course;
        $resource = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => 'inventory.txt']);
        $context = context_module::instance($resource->cmid);
        $file = get_file_storage()->get_file($context->id, 'mod_resource', 'content', 0, '/', 'inventory.txt');
        $source = source_registry::register($course->id, $resource->cmid, $file->get_id());
        foreach ($jobs as [$processingorigin, $state]) {
            $needles[] = $key = bin2hex(random_bytes(24));
            $DB->insert_record('local_rayeshcore_jobs', (object) [
                'courseid' => $course->id, 'userid' => $admin->id, 'sourceid' => $source->id,
                'configuration' => $configuration, 'requestkey' => $key, 'processingorigin' => $processingorigin,
                'state' => $state, 'nextdispatch' => $now + HOURSECS,
                'timecreated' => $now - WEEKSECS, 'timemodified' => $now - WEEKSECS,
            ]);
        }
    }
    foreach ([[null, null], [$origin, null], [processing_erasure::NOT_DISPATCHED, null], [null, $now]] as [$owner, $completed]) {
        $key = $completed === null ? bin2hex(random_bytes(24)) : null;
        if ($key !== null) {
            $needles[] = $key;
        }
        $erasures[] = $DB->insert_record('local_rayeshcore_erasure', (object) [
            'requestkey' => $key, 'processingorigin' => $owner, 'nextattempt' => $now + HOURSECS, 'timecompleted' => $completed,
        ]);
    }

    $generator->enrol_user($teacher->id, $courses[0]->id, 'editingteacher');
    \core\session\manager::set_user($teacher);
    try {
        operator_reports::local_health($courses[0]->id);
        throw new RuntimeException('A course editing teacher accessed the system Operations inventory.');
    } catch (required_capability_exception $exception) {
        $assert($exception->errorcode === 'nopermissions', 'The system capability did not deny this operator request.');
    }

    \core\session\manager::set_user($operator);
    $report = operator_reports::local_health();
    $scoped = operator_reports::local_health($courses[0]->id);
    $assert(($report['unresolvedjobs'] ?? -1) === ($baseline['unresolvedjobs'] ?? 0) + 3,
        'Expected three additional jobs without a recorded processing origin across both courses.');
    $assert(($scoped['unresolvedjobs'] ?? -1) === 2, 'Expected exactly two unresolved jobs in the selected course.');
    $assert($scoped['erasure'] === null, 'Course-scoped reports must exclude the global erasure outbox.');
    $assert(($report['erasure']['unresolved'] ?? -1) === ($baseline['erasure']['unresolved'] ?? 0) + 1,
        'Expected one additional pending erasure without a recorded processing origin.');
    $assert($report['erasure']['pending'] === $baseline['erasure']['pending'] + 3,
        'The overall pending count must include known and unknown processing origins.');
    $assert($report['erasure']['completed'] === $baseline['erasure']['completed'] + 1,
        'Completed erasures must be counted only under acknowledgements.');
    $snapshot = json_encode([$report, $scoped], JSON_THROW_ON_ERROR);
    foreach ([$origin, 'private configuration marker', ...$needles] as $privatevalue) {
        $assert(!str_contains($snapshot, $privatevalue), 'Operations exposed a private processing value.');
    }
    echo "PASS: unresolved origin inventory, course scope, capability enforcement, and redacted totals.\n";
} finally {
    \core\session\manager::set_user($admin);
    foreach ($erasures as $id) {
        $DB->delete_records('local_rayeshcore_erasure', ['id' => $id]);
    }
    foreach ($courses as $course) {
        $DB->delete_records('local_rayeshcore_jobs', ['courseid' => $course->id]);
        $DB->delete_records('local_rayeshcore_source_revs', ['courseid' => $course->id]);
        delete_course($course, false);
    }
    delete_role($role);
    delete_user($teacher);
    delete_user($operator);
}
