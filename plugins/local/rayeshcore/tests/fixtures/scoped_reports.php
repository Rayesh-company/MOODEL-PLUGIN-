<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_aiquizgen\quiz_publication;
use local_rayeshcore\artifact_registry;
use local_rayeshcore\assessment_reports;
use local_rayeshcore\course_jobs;
use local_rayeshcore\operator_reports;
use local_rayeshcore\processing_client;
use local_rayeshcore\release_authorization;
use local_rayeshcore\source_registry;
use mod_quiz\quiz_attempt;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/questionlib.php');

if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    throw new RuntimeException('Run this fixture only in the isolated Rayesh qualification instance.');
}

$expectfailure = static function (callable $call, string $code): void {
    try {
        $call();
    } catch (moodle_exception $exception) {
        if ($exception->errorcode !== $code) {
            throw $exception;
        }
        return;
    }
    throw new RuntimeException("Expected $code.");
};

$generator = \core\test\testing_util::get_data_generator();
$admin = get_admin();
\core\session\manager::set_user($admin);
$suffix = bin2hex(random_bytes(5));
$course = $generator->create_course(['shortname' => 'rayesh-reports-' . $suffix, 'groupmode' => SEPARATEGROUPS, 'showgrades' => 1]);
$context = context_course::instance($course->id);
$roles = [];
$users = [];
$source = $package = $artifact = $revision = $approval = null;

try {
    foreach (['publisher', 'author', 'marks', 'responses', 'learner', 'other'] as $name) {
        $users[$name] = $generator->create_user(['username' => 'rayesh-reports-' . $name . '-' . $suffix]);
    }
    $roles[] = $authorrole = create_role('Synthetic author', 'reportsauthor' . $suffix, '');
    $roles[] = $marksrole = create_role('Synthetic marks-only teacher', 'reportsmarks' . $suffix, '');
    foreach (['local/rayeshcore:usestudio', 'local/rayeshcore:manageartifacts', 'moodle/course:view'] as $capability) {
        assign_capability($capability, CAP_ALLOW, $authorrole, $context->id);
    }
    foreach (['mod/quiz:viewreports', 'quiz/statistics:view', 'mod/quiz:grade'] as $capability) {
        assign_capability($capability, CAP_PROHIBIT, $marksrole, $context->id);
    }
    $generator->enrol_user($users['author']->id, $course->id, $authorrole);
    $generator->enrol_user($users['publisher']->id, $course->id, 'editingteacher');
    foreach (['marks', 'responses'] as $name) {
        $generator->enrol_user($users[$name]->id, $course->id, 'teacher');
    }
    role_assign($marksrole, $users['marks']->id, $context->id);
    foreach (['learner', 'other'] as $name) {
        $generator->enrol_user($users[$name]->id, $course->id, 'student');
    }
    $group = $generator->create_group(['courseid' => $course->id]);
    $othergroup = $generator->create_group(['courseid' => $course->id]);
    foreach (['marks', 'responses', 'learner', 'other'] as $name) {
        $generator->create_group_member(['groupid' => $group->id, 'userid' => $users[$name]->id]);
    }
    $generator->create_group_member(['groupid' => $othergroup->id, 'userid' => $users['other']->id]);

    $resource = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => 'reports-fixture.txt']);
    $filecontext = context_module::instance($resource->cmid);
    $file = get_file_storage()->get_file($filecontext->id, 'mod_resource', 'content', 0, '/', 'reports-fixture.txt');
    $bank = \core_question\local\bank\question_bank_helper::create_default_open_instance($course, 'Report fixture question bank');
    question_get_default_category(context_module::instance($bank->id)->id, true);
    $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 1], '*', MUST_EXIST);

    \core\session\manager::set_user($users['publisher']);
    $source = source_registry::register($course->id, $resource->cmid, $file->get_id());
    $package = artifact_registry::create_package($course->id, 'Report fixture');
    $artifact = artifact_registry::create_artifact($course->id, $package->id, 'quiz', 'Report fixture');
    $revision = artifact_registry::add_revision($course->id, $artifact->id, [
        'kind' => 'quiz_draft', 'sourceRevisionId' => (int) $source->id,
        'questions' => [[
            'qtype' => 'truefalse', 'name' => 'Report fixture question', 'questiontext' => 'Is the fixture synthetic?',
            'generalfeedback' => '', 'mark' => 1, 'defaultmark' => 1, 'correctanswer' => true,
            'feedbacktrue' => '', 'feedbackfalse' => '',
            'evidence' => ['sourceRevisionId' => (int) $source->id, 'quote' => $file->get_content()],
        ]],
    ], [(int) $source->id]);
    $approval = release_authorization::approve($course->id, $revision->id, $revision->contenthash);
    $settings = [
        'title' => 'Approved group report fixture', 'sectionid' => (int) $section->id, 'bankcmid' => (int) $bank->id,
        'purpose' => 'graded', 'groupid' => (int) $group->id, 'timeopen' => 0, 'timeclose' => 0,
        'timelimit' => 0, 'attempts' => 1, 'grade' => 4, 'feedback' => 'never',
    ];
    // A forced visible-groups course would override the native Quiz report boundary.
    update_course((object) ['id' => $course->id, 'groupmode' => VISIBLEGROUPS, 'groupmodeforce' => 1]);
    $expectfailure(static fn() => release_authorization::authorize($course->id, $revision->id, $settings), 'releasedestination');
    update_course((object) ['id' => $course->id, 'groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 0]);
    $course = get_course($course->id);
    $authorization = release_authorization::authorize($course->id, $revision->id, $settings);
    $publication = quiz_publication::publish($course->id, $authorization->id);
    $module = get_coursemodule_from_id('quiz', $publication->nativecmid, $course->id, false, MUST_EXIST);
    $modulecontext = context_module::instance($module->id);
    if ((int) groups_get_activity_groupmode($module, $course) !== SEPARATEGROUPS) {
        throw new RuntimeException('The published Quiz did not retain a native separate-groups boundary.');
    }

    $attempts = [];
    $quizgenerator = $generator->get_plugin_generator('mod_quiz');
    foreach (['learner', 'other'] as $name) {
        \core\session\manager::set_user($users[$name]);
        if (!get_fast_modinfo($course)->get_cm($module->id)->uservisible) {
            throw new RuntimeException('A learner in the selected group could not open the native Quiz.');
        }
        $attempt = $quizgenerator->create_attempt($publication->nativeinstanceid, $users[$name]->id);
        $attempts[$name] = $attempt->id;
        $attemptobj = quiz_attempt::create($attempt->id);
        $question = $attemptobj->get_question_attempt(1);
        $attemptobj->process_submitted_actions(time(), false, [
            $question->get_control_field_name('sequencecheck') => (string) $question->get_sequence_check_count(),
            $question->get_qt_field_name('answer') => '1',
        ]);
        $attemptobj->process_submit(time(), false);
        $attemptobj->process_grade_submission(time());
    }
    \core\session\manager::set_user($admin);
    groups_remove_member($group->id, $users['other']->id);

    \core\session\manager::set_user($users['responses']);
    $response = assessment_reports::links($course)['responses'][(int) $module->id] ?? [];
    if (empty($response['url']) || $response['url']->get_param('mode') !== 'responses'
            || !quiz_attempt::create($attempts['learner'])->is_review_allowed()
            || quiz_attempt::create($attempts['other'])->is_review_allowed()
            || !groups_group_visible($group->id, $course, $module) || groups_group_visible($othergroup->id, $course, $module)) {
        throw new RuntimeException('Native response reporting did not enforce current separate-group membership.');
    }
    \core\session\manager::set_user($users['marks']);
    $marks = assessment_reports::links($course);
    if (!$marks['marks'] || $marks['marks']->get_path() !== '/grade/report/grader/index.php' || $marks['responses']
            || quiz_attempt::create($attempts['learner'])->is_review_allowed()
            || has_capability('mod/quiz:grade', $modulecontext) || groups_group_visible($othergroup->id, $course)) {
        throw new RuntimeException('The native marks-only role gained access to student responses.');
    }
    \core\session\manager::set_user($admin);
    update_course((object) ['id' => $course->id, 'groupmode' => NOGROUPS, 'groupmodeforce' => 0]);
    $differentgroups = get_course($course->id);
    \core\session\manager::set_user($users['marks']);
    if (assessment_reports::links($differentgroups)['marks']) {
        throw new RuntimeException('A course grader shortcut would bypass the grouped Quiz audience.');
    }
    \core\session\manager::set_user($users['publisher']);
    if (!assessment_reports::links($differentgroups)['marks']) {
        throw new RuntimeException('A teacher with access to all course groups lost the native grader shortcut.');
    }
    \core\session\manager::set_user($admin);
    update_course((object) ['id' => $course->id, 'groupmode' => SEPARATEGROUPS, 'groupmodeforce' => 0]);
    $course = get_course($course->id);
    \core\session\manager::set_user($users['learner']);
    $own = assessment_reports::links($course);
    if (!$own['marks'] || $own['marks']->get_path() !== '/grade/report/user/index.php' || $own['marks']->get_param('userid') !== null
            || $own['responses'] || !quiz_attempt::create($attempts['learner'])->is_own_attempt()
            || quiz_attempt::create($attempts['other'])->is_review_allowed()) {
        throw new RuntimeException('The learner report did not remain scoped to the current user.');
    }
    \core\session\manager::set_user($users['author']);
    $author = assessment_reports::links($course);
    if ($author['marks'] || $author['responses'] || !has_capability('local/rayeshcore:manageartifacts', $context)) {
        throw new RuntimeException('Generation-only access inherited a learner data report.');
    }
    $expectfailure(static fn() => operator_reports::local_health($course->id), 'nopermissions');
    $expectfailure(static fn() => processing_client::operations($course->id), 'nopermissions');

    \core\session\manager::set_user($users['publisher']);
    if (getenv('RAYESH_FIXTURE_TEST_OPERATIONS_TLS') === '1') {
        $endpoint = getenv('RAYESH_FIXTURE_PROCESSING_URL');
        $token = getenv('RAYESH_FIXTURE_PROCESSING_SECRET');
        if (!$endpoint || !$token || parse_url($endpoint, PHP_URL_HOST) !== 'host.docker.internal') {
            throw new RuntimeException('Provide the isolated verified HTTPS processing endpoint.');
        }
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

        $marker = 'Synthetic objective absent from the diagnostics';
        $failureid = course_jobs::enqueue($course->id, $source->id, null, $package->id, [
            'title' => $marker, 'language' => 'en', 'count' => 1, 'types' => ['ordering'],
        ]);
        \core\session\manager::set_user($admin);
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $DB->set_field('local_rayeshcore_jobs', 'nextdispatch', time(), ['id' => $failureid]);
            course_jobs::run_pending();
            $job = $DB->get_record('local_rayeshcore_jobs', ['id' => $failureid], '*', MUST_EXIST);
            if (!course_jobs::cancellable($job->state)) {
                break;
            }
            usleep(250000);
        }
        $local = operator_reports::local_health($course->id);
        $remote = processing_client::operations($course->id);
        $failure = $remote['failures'][0] ?? [];
        if ($job->state !== 'insufficientevidence' || !isset($local['failures'][$failureid])
                || $local['failures'][$failureid]->backendid !== ($failure['jobId'] ?? null)
                || ($failure['code'] ?? null) !== 'insufficient_evidence' || ($failure['attempt'] ?? null) !== 1
                || $remote['workloads'][0]['failed24h'] !== 1 || str_contains(json_encode([$local, $remote]), $marker)) {
            throw new RuntimeException('The verified TLS operations view did not correlate and redact the worker failure.');
        }
        \core\session\manager::set_user($users['publisher']);
    }
    for ($index = 0; $index < 8; $index++) {
        $jobid = course_jobs::enqueue($course->id, $source->id);
        $DB->set_field('local_rayeshcore_jobs', 'nextdispatch', time() + HOURSECS, ['id' => $jobid]);
    }
    $expectfailure(static fn() => course_jobs::enqueue($course->id, $source->id), 'processingquota');
    \core\session\manager::set_user($admin);
    $health = operator_reports::local_health($course->id);
    if ((int) ($health['publications']['published']->total ?? 0) !== 1 || (int) ($health['states']['pending']->total ?? 0) !== 8) {
        throw new RuntimeException('The operator did not see scoped Publication and pending job totals.');
    }
    echo "Scoped native assessment reports, quotas and Moodle operational visibility passed.\n";
} finally {
    \core\session\manager::set_user($admin);
    $DB->delete_records('local_rayeshcore_jobs', ['courseid' => $course->id]);
    if ($revision) {
        $DB->delete_records('local_rayeshcore_publications', ['revisionid' => $revision->id]);
    }
    if ($approval) {
        $DB->delete_records('local_rayeshcore_release_auths', ['approvalid' => $approval->id]);
        $DB->delete_records('local_rayeshcore_approvals', ['id' => $approval->id]);
    }
    if ($revision) {
        $DB->delete_records('local_rayeshcore_artifact_revs', ['id' => $revision->id]);
    }
    if ($artifact) {
        $DB->delete_records('local_rayeshcore_artifacts', ['id' => $artifact->id]);
    }
    if ($package) {
        $DB->delete_records('local_rayeshcore_packages', ['id' => $package->id]);
    }
    if ($source) {
        $DB->delete_records('local_rayeshcore_source_links', ['sourceid' => $source->id]);
        $DB->delete_records('local_rayeshcore_source_revs', ['id' => $source->id]);
    }
    delete_course($course, false);
    foreach ($roles as $roleid) {
        delete_role($roleid);
    }
    foreach ($users as $user) {
        delete_user($user);
    }
}
