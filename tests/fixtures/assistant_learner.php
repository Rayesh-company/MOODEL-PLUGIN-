<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

// Explicit local integration check. Creates temporary native records and deletes them in finally.
// Run inside the development web container with RAYESH_RUN_LOCAL_LEARNER_FIXTURE=1.
if (PHP_SAPI !== 'cli' || getenv('RAYESH_RUN_LOCAL_LEARNER_FIXTURE') !== '1') {
    throw new RuntimeException('Set RAYESH_RUN_LOCAL_LEARNER_FIXTURE=1 to run this local learner integration check.');
}

define('CLI_SCRIPT', true);
require dirname(__DIR__, 4) . '/config.php';
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/group/lib.php');

use mod_rayeshassistant\activity;
use mod_rayeshassistant\answer;
use mod_rayeshassistant\answer_output;
use mod_rayeshassistant\conversation_history;

if ($CFG->wwwroot !== 'http://localhost:8080') {
    throw new RuntimeException('This fixture is restricted to the localhost:8080 development installation.');
}
$assert = static function (bool $valid, string $message): void {
    if (!$valid) {
        throw new RuntimeException($message);
    }
};
$emit = static function (array $result): void {
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
};
$admin = get_admin();
\core\session\manager::set_user($admin);
$course = get_course(3);
$cmid = 12;
$access = activity::require_view($cmid);
$assert((int) $access['course']->id === 3 && $access['instance']->mode === 'explain',
    'The target must be the development Explain activity in course 3.');
$group = $DB->get_record('groups', ['id' => 1, 'courseid' => 3], '*', MUST_EXIST);
$scope = activity::publication_ids((int) $access['instance']->id);
$assert($scope !== [], 'The target Assistant needs indexed course materials.');
$manual = enrol_get_plugin('manual');
$instances = array_filter(enrol_get_instances(3, true), static fn($instance) => $instance->enrol === 'manual');
$enrolinstance = reset($instances);
$assert($manual && $enrolinstance, 'An enabled manual enrollment instance is required.');
$roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
$student = null;
$historyactivity = null;
$originalnoemail = $CFG->noemailever ?? null;
$originalrecycle = $CFG->forced_plugin_settings['tool_recyclebin']['coursebinenable'] ?? null;
$CFG->noemailever = true;
$CFG->forced_plugin_settings['tool_recyclebin']['coursebinenable'] = 0;

try {
    $suffix = bin2hex(random_bytes(6));
    $userid = \core\user::create_user((object) [
        'username' => 'rayesh-learner-' . $suffix,
        'auth' => 'manual',
        'password' => 'T9!a' . bin2hex(random_bytes(32)),
        'firstname' => 'Temporary',
        'lastname' => 'Rayesh learner fixture',
        'email' => 'rayesh-learner-' . $suffix . '@example.invalid',
        'confirmed' => 1,
        'mnethostid' => $CFG->mnet_localhost_id,
        'lang' => 'fa',
        'maildisplay' => 0,
    ]);
    $student = \core\user::get_user($userid, '*', MUST_EXIST);
    $manual->enrol_user($enrolinstance, $userid, $roleid, time() - MINSECS);
    groups_add_member($group, $student);

    \core\session\manager::set_user($student);
    $assert(!is_siteadmin() && !has_capability('moodle/course:manageactivities', context_course::instance(3)),
        'The temporary account must have ordinary learner permissions.');
    $assert(activity::refresh_view($cmid) !== null, 'The enrolled group member cannot access the test Assistant.');
    $question = 'سیستم بدون حافظه چیست؟';
    $started = hrtime(true);
    $courseanswer = answer::ask($cmid, $question);
    $courselatency = round((hrtime(true) - $started) / 1e9, 3);
    $assert($courseanswer['status'] === 'grounded' && !empty($courseanswer['answer'])
        && !empty($courseanswer['citations']), 'The learner did not receive a cited course explanation.');
    $assert(preg_match('/\[[1-9][0-9]*\]/', $courseanswer['answer']) === 1,
        'The course explanation has no numbered citation.');
    $html = answer_output::render($cmid, $courseanswer);
    $assert(str_contains($html, '/mod/rayeshassistant/citation.php?id=' . $cmid),
        'The answer renderer omitted the approved passage link.');
    $emit(['check' => 'learner_course_answer', 'status' => $courseanswer['status'],
        'answer' => $courseanswer['answer'], 'citations' => count($courseanswer['citations']), 'elapsed_seconds' => $courselatency]);

    $started = hrtime(true);
    $general = answer::ask($cmid, 'لطفاً یک توضیح عمومی دربارهٔ درهم‌تنیدگی کوانتومی بده.');
    $assert($general['status'] === 'general' && !empty($general['general']) && empty($general['answer']),
        'The general-knowledge request was not returned as a separately labeled supplement.');
    $generalhtml = answer_output::render($cmid, $general);
    $assert(str_contains($generalhtml, s(get_string('generalknowledge', 'mod_rayeshassistant'))),
        'The general explanation has no visible general-knowledge label.');
    $assert(preg_match('/\[[1-9][0-9]*\]/', $general['general']) !== 1,
        'General knowledge was attributed to course citation numbers.');
    $emit(['check' => 'learner_general_answer', 'status' => $general['status'], 'general' => $general['general'],
        'elapsed_seconds' => round((hrtime(true) - $started) / 1e9, 3)]);

    \core\session\manager::set_user($admin);
    $historyactivity = add_moduleinfo((object) [
        'modulename' => 'rayeshassistant',
        'module' => $DB->get_field('modules', 'id', ['name' => 'rayeshassistant'], MUST_EXIST),
        'name' => 'Temporary learner history fixture ' . $suffix,
        'section' => 0, 'visible' => 1, 'visibleoncoursepage' => 1,
        'mode' => 'explain', 'retentiondays' => 7, 'sourceids' => $scope,
        'intro' => '', 'introformat' => FORMAT_PLAIN, 'completion' => 0,
    ], $course);
    $historycmid = (int) $historyactivity->coursemodule;
    \core\session\manager::set_user($student);
    conversation_history::remember($historycmid, $question, $courseanswer);
    $turns = conversation_history::read($historycmid);
    $assert(count($turns) === 1 && ($turns[0]['response']['answer'] ?? null) === $courseanswer['answer'],
        'The learner history lost its generated explanation.');
    $emit(['check' => 'learner_history_replay', 'status' => 'passed']);

    \core\session\manager::set_user($admin);
    groups_remove_member($group, $student);
    \core\session\manager::set_user($student);
    $assert(activity::refresh_view($cmid) === null, 'Removing group membership did not deny Assistant access.');
    $assert(answer::release_buffered($cmid, $courseanswer)['status'] === 'unavailable',
        'A buffered answer escaped after group membership was removed.');
    $assert(activity::refresh_view($historycmid) !== null,
        'The public history fixture should remain accessible to the enrolled learner.');
    $turns = conversation_history::read($historycmid);
    $assert(count($turns) === 1 && $turns[0]['response']['status'] === 'historyrestricted'
        && !isset($turns[0]['response']['answer']),
        'The history retained generated source content after evidence access was removed.');
    $emit(['check' => 'learner_access_and_history_revocation', 'status' => 'passed']);

    \core\session\manager::set_user($admin);
    $manual->unenrol_user($enrolinstance, $student->id);
    \core\session\manager::set_user($student);
    $assert(activity::refresh_view($historycmid) === null, 'Unenrollment did not revoke native Assistant access.');
    $emit(['check' => 'learner_unenrollment', 'status' => 'passed']);
} finally {
    \core\session\manager::set_user($admin);
    try {
        if ($historyactivity) {
            course_delete_module((int) $historyactivity->coursemodule);
        }
    } finally {
        if ($student) {
            $manual->unenrol_user($enrolinstance, $student->id);
            \core\user::delete_user($student);
        }
        if ($originalnoemail === null) {
            unset($CFG->noemailever);
        } else {
            $CFG->noemailever = $originalnoemail;
        }
        if ($originalrecycle === null) {
            unset($CFG->forced_plugin_settings['tool_recyclebin']['coursebinenable']);
        } else {
            $CFG->forced_plugin_settings['tool_recyclebin']['coursebinenable'] = $originalrecycle;
        }
        $emit(['check' => 'temporary_records_cleanup', 'status' => 'completed']);
    }
}
