<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use core_courseformat\formatactions;
use local_aiquizgen\quiz_publication;
use local_rayeshcore\artifact_registry;
use local_rayeshcore\release_authorization;
use local_rayeshcore\source_lifecycle;
use local_rayeshcore\source_registry;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/questionlib.php');

if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    throw new RuntimeException('Run this fixture only in the isolated Rayesh qualification instance.');
}

if (($argv[1] ?? '') === 'reconcile') {
    $course = get_course((int) $argv[2]);
    if (!str_starts_with($course->shortname, 'rayesh-lifecycle-')) {
        throw new RuntimeException('The reconciliation worker requires a fixture course.');
    }
    source_lifecycle::reconcile_course($course->id, (int) $argv[3]);
    exit;
}

$expectfailure = static function (callable $action, string $code): void {
    try {
        $action();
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
$course = $generator->create_course(['shortname' => 'rayesh-lifecycle-' . $suffix]);
$other = $generator->create_course(['shortname' => 'rayesh-lifecycle-other-' . $suffix]);
$teacher = $generator->create_user(['username' => 'rayesh-lifecycle-teacher-' . $suffix]);
$student = $generator->create_user(['username' => 'rayesh-lifecycle-student-' . $suffix]);
$package = $artifact = $revision = $approval = null;
try {
    $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
    $generator->enrol_user($teacher->id, $other->id, 'editingteacher');
    $generator->enrol_user($student->id, $course->id, 'student');
    $create = static function (stdClass $course, string $name, int $section = 1) use ($generator, $teacher): array {
        $resource = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => $name, 'section' => $section]);
        $context = context_module::instance($resource->cmid);
        $file = get_file_storage()->get_file($context->id, 'mod_resource', 'content', 0, '/', $name);
        \core\session\manager::set_user($teacher);
        $source = source_registry::register($course->id, $resource->cmid, $file->get_id());
        return [$source, $resource, $file];
    };
    [$source, $resource, $file] = $create($course, 'assessment.txt');
    $bank = \core_question\local\bank\question_bank_helper::create_default_open_instance($course, 'Withdrawal bank');
    question_get_default_category(context_module::instance($bank->id)->id, true);
    $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 1], '*', MUST_EXIST);
    $package = artifact_registry::create_package($course->id, 'Source withdrawal');
    $artifact = artifact_registry::create_artifact($course->id, $package->id, 'quiz', 'Reviewed assessment');
    $revision = artifact_registry::add_revision($course->id, $artifact->id, [
        'kind' => 'quiz_draft', 'sourceRevisionId' => (int) $source->id,
        'questions' => [[
            'qtype' => 'truefalse', 'name' => 'Reviewed question', 'questiontext' => 'Is the given statement true?',
            'generalfeedback' => '', 'mark' => 2, 'defaultmark' => 2,
            'correctanswer' => true, 'feedbacktrue' => 'Correct.', 'feedbackfalse' => 'Review the comparison.',
            'evidence' => ['sourceRevisionId' => (int) $source->id, 'quote' => $file->get_content()],
        ]],
    ], [(int) $source->id]);
    $approval = release_authorization::approve($course->id, $revision->id, $revision->contenthash);
    $settings = [
        'title' => 'Published derivative', 'sectionid' => (int) $section->id, 'bankcmid' => (int) $bank->id,
        'purpose' => 'graded', 'groupid' => 0, 'timeopen' => 0, 'timeclose' => 0, 'timelimit' => 0,
        'attempts' => 2, 'grade' => 20, 'feedback' => 'never',
    ];
    $authorization = release_authorization::authorize($course->id, $revision->id, $settings);
    $published = quiz_publication::publish($course->id, $authorization->id);
    $settings['title'] = 'Unfinished publication';
    $unfinishedauth = release_authorization::authorize($course->id, $revision->id, $settings);
    $hidden = quiz_publication::publish($course->id, $unfinishedauth->id, activate: false);
    $jobid = $DB->insert_record('local_rayeshcore_jobs', (object) [
        'courseid' => $course->id, 'userid' => $teacher->id, 'sourceid' => $source->id,
        'packageid' => $package->id, 'revisionid' => $revision->id, 'requestkey' => bin2hex(random_bytes(24)),
        'state' => 'failed', 'nextdispatch' => 0, 'timecreated' => time(), 'timemodified' => time(),
    ]);

    \core\session\manager::set_user($student);
    $expectfailure(static fn() => source_lifecycle::withdraw($course->id, $source->id), 'nopermissions');
    $attempt = $generator->get_plugin_generator('mod_quiz')->create_attempt($published->nativeinstanceid, $student->id);
    $quizattempt = \mod_quiz\quiz_attempt::create($attempt->id);
    $questionattempt = $quizattempt->get_question_attempt(1);
    $quizattempt->process_submitted_actions(time(), false, [
        $questionattempt->get_control_field_name('sequencecheck') => (string) $questionattempt->get_sequence_check_count(),
        $questionattempt->get_qt_field_name('answer') => '1',
    ]);
    $quizattempt->process_submit(time(), false);
    $quizattempt->process_grade_submission(time());
    $finished = $DB->get_record('quiz_attempts', ['id' => $attempt->id], '*', MUST_EXIST);
    $grade = $DB->get_field('quiz_grades', 'grade', ['quiz' => $published->nativeinstanceid, 'userid' => $student->id], MUST_EXIST);
    if ($finished->state !== 'finished' || (float) $grade !== 20.0) {
        throw new RuntimeException('A completed official grade is required for the withdrawal fixture.');
    }

    \core\session\manager::set_user($teacher);
    $expectfailure(static fn() => source_lifecycle::impact($other->id, $source->id, 0, 10), 'sourceunavailable');
    $expectfailure(static fn() => source_lifecycle::withdraw($other->id, $source->id), 'sourceunavailable');
    if (source_lifecycle::withdraw($course->id, $source->id) !== source_lifecycle::MANUAL) {
        throw new RuntimeException('A course owner could not withdraw the exact Source Revision.');
    }
    $expectfailure(static fn() => source_registry::resolve($course->id, $source->id), 'sourcewithdrawn');
    $expectfailure(static fn() => source_registry::register($course->id, $resource->cmid, $file->get_id()), 'sourcewithdrawn');
    $expectfailure(static fn() => quiz_publication::publish($course->id, $unfinishedauth->id), 'sourcewithdrawn');
    $impact = source_lifecycle::impact($course->id, $source->id, 0, 10);
    if ((int) $impact['source']->withdrawnby !== (int) $teacher->id
            || $impact['totals'] !== ['jobs' => 1, 'revisions' => 1, 'publications' => 2]
            || !isset($impact['jobs'][$jobid], $impact['revisions'][$revision->id],
                $impact['publications'][$hidden->id], $impact['publications'][$published->id])
            || isset($impact['revisions'][$revision->id]->payloadjson) || isset($impact['source']->nativehash)) {
        throw new RuntimeException('Course-scoped impact did not track the expected IDs without old source text.');
    }
    $studentmodinfo = get_fast_modinfo($course->id, $student->id);
    if ($studentmodinfo->get_cm($hidden->nativecmid)->uservisible || !$studentmodinfo->get_cm($published->nativecmid)->uservisible
            || $DB->get_record('quiz_attempts', ['id' => $attempt->id], '*', MUST_EXIST) != $finished
            || $DB->get_field('quiz_grades', 'grade', ['quiz' => $published->nativeinstanceid, 'userid' => $student->id]) !== $grade) {
        throw new RuntimeException('Source withdrawal changed academic records or activated an unfinished publication.');
    }

    [$previous, $replacedmodule, $previousfile] = $create($course, 'replacement.txt');
    $previousfile->replace_file_with(get_file_storage()->create_file_from_string([
        'contextid' => $previousfile->get_contextid(), 'component' => 'mod_resource', 'filearea' => 'content',
        'itemid' => 0, 'filepath' => '/', 'filename' => 'replacement-new.txt',
    ], 'Replacement text.'));
    $expectfailure(static fn() => source_registry::resolve($course->id, $previous->id), 'sourcechanged');
    if (source_lifecycle::withdrawal_reason($course->id, $previous->id) !== source_lifecycle::REPLACED) {
        throw new RuntimeException('The old source bytes did not yield a durable replacement tombstone.');
    }

    $parent = course_create_section($course->id);
    $subsection = $generator->create_module('subsection', ['course' => $course->id, 'section' => $parent->section]);
    $delegated = get_fast_modinfo($course->id)->get_cm($subsection->cmid)->get_delegated_section_info();
    [$restricted, $nested, $nestedfile] = $create($course, 'nested.txt', $delegated->section);
    $group = $generator->create_group(['courseid' => $course->id]);
    $condition = json_encode(\core_availability\tree::get_root_json([
        \availability_group\condition::get_json($group->id),
    ]), JSON_THROW_ON_ERROR);
    course_update_section($course, $parent, ['availability' => $condition]);
    if (!get_fast_modinfo($course->id)->get_cm($nested->cmid)->uservisible) {
        throw new RuntimeException('The teacher bypass must still see the restricted resource in Moodle.');
    }
    $expectfailure(static fn() => source_registry::resolve($course->id, $restricted->id), 'sourcewithdrawn');
    $expectfailure(static fn() => source_registry::register($course->id, $nested->cmid, $nestedfile->get_id()), 'sourceunavailable');
    course_update_section($course, $parent, ['availability' => null]);
    if (source_lifecycle::withdrawal_reason($course->id, $restricted->id) !== source_lifecycle::RESTRICTED) {
        throw new RuntimeException('The section access tombstone did not survive restoring access.');
    }

    [$deleted, $deletedmodule] = $create($course, 'delete.txt');
    formatactions::cm($course->id)->delete($deletedmodule->cmid);
    $expectfailure(static fn() => source_registry::resolve($course->id, $deleted->id), 'sourcewithdrawn');
    if (source_lifecycle::withdrawal_reason($course->id, $deleted->id) !== source_lifecycle::DELETED) {
        throw new RuntimeException('Deleting a native activity did not retire the registered revision.');
    }

    [$coursehidden] = $create($other, 'course-hidden.txt');
    \core\session\manager::set_user($admin);
    update_course((object) ['id' => $other->id, 'visible' => 0]);
    \core\session\manager::set_user($teacher);
    $expectfailure(static fn() => source_registry::resolve($other->id, $coursehidden->id), 'sourcewithdrawn');
    if (source_lifecycle::withdrawal_reason($other->id, $coursehidden->id) !== source_lifecycle::RESTRICTED) {
        throw new RuntimeException('Hiding the course did not withdraw its source revision.');
    }

    $regressions = [];
    [$limited, $limitedmodule] = $create($course, 'only-visible-with-native-access.txt');
    $limitedcontext = context_module::instance($limitedmodule->cmid);
    $role = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
    if (source_lifecycle::impact($course->id, $limited->id, 0, 10)['source']->filename !== 'only-visible-with-native-access.txt') {
        throw new RuntimeException('The owner with underlying native access could not identify the active source.');
    }
    assign_capability('mod/resource:view', CAP_PROHIBIT, $role, $limitedcontext->id, true);
    reload_all_capabilities();
    $limitedimpact = source_lifecycle::impact($course->id, $limited->id, 0, 10);
    $limitedlist = source_lifecycle::list_course($course->id, 0, 20);
    if (!empty($limitedimpact['source']->filename) || !empty($limitedlist['records'][$limited->id]->filename)) {
        $regressions[] = 'Source withdrawal metadata exposed an active filename without underlying native access.';
    }

    [$scheduled, $scheduledmodule] = $create($course, 'reconcile-after-contention.txt');
    $lock = \core\lock\lock_config::get_lock_factory('local_rayeshcore_source_use')->get_lock((string) $scheduled->id, 1);
    if (!$lock) {
        throw new RuntimeException('The fixture could not hold the dispatch and publication source mutex.');
    }
    try {
        // Change native Moodle state without an event so the independent worker supplies the reconciliation.
        $DB->set_field('course_modules', 'visible', 0, ['id' => $scheduledmodule->cmid]);
        rebuild_course_cache($course->id, true);
        $worker = proc_open(
            [PHP_BINARY, __FILE__, 'reconcile', (string) $course->id, (string) $scheduledmodule->cmid],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname($CFG->dirroot),
        );
        if (!is_resource($worker)) {
            throw new RuntimeException('Could not start the Source Lifecycle reconciliation worker.');
        }
        $diagnostics = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($worker) !== 0 || $diagnostics !== '') {
            throw new RuntimeException('Reconciliation worker failed: ' . $diagnostics);
        }
        if ($DB->get_field('local_rayeshcore_source_revs', 'timewithdrawn', ['id' => $scheduled->id], MUST_EXIST) !== null) {
            $regressions[] = 'Automatic withdrawal bypassed the held dispatch and publication source mutex.';
        }
    } finally {
        $lock->release();
    }
    if ($regressions) {
        throw new RuntimeException(implode(PHP_EOL, $regressions));
    }
    $DB->set_field('local_rayeshcore_source_revs', 'timechecked', 0, ['id' => $scheduled->id]);
    source_lifecycle::run_pending();
    if ($DB->get_field('local_rayeshcore_source_revs', 'withdrawnreason', ['id' => $scheduled->id], MUST_EXIST)
            !== source_lifecycle::RESTRICTED) {
        throw new RuntimeException('Scheduled reconciliation did not retire the inaccessible source after the lock released.');
    }
    echo "Source lifecycle and independently released native grades fixture passed.\n";
} finally {
    \core\session\manager::set_user($admin);
    $DB->delete_records('local_rayeshcore_jobs', ['courseid' => $course->id]);
    if ($revision) {
        $DB->delete_records('local_rayeshcore_source_links', ['revisionid' => $revision->id]);
        $DB->delete_records('local_rayeshcore_publications', ['revisionid' => $revision->id]);
        $DB->delete_records('local_rayeshcore_approvals', ['revisionid' => $revision->id]);
        $DB->delete_records('local_rayeshcore_artifact_revs', ['id' => $revision->id]);
    }
    if ($approval) {
        $DB->delete_records('local_rayeshcore_release_auths', ['approvalid' => $approval->id]);
    }
    if ($artifact) {
        $DB->delete_records('local_rayeshcore_artifacts', ['id' => $artifact->id]);
    }
    if ($package) {
        $DB->delete_records('local_rayeshcore_packages', ['id' => $package->id]);
    }
    $DB->delete_records('local_rayeshcore_source_revs', ['courseid' => $course->id]);
    $DB->delete_records('local_rayeshcore_source_revs', ['courseid' => $other->id]);
    delete_course($course, false);
    delete_course($other, false);
    delete_user($student);
    delete_user($teacher);
}
