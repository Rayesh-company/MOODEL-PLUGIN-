<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use local_aiquizgen\quiz_publication;
use local_rayeshcore\artifact_registry;
use local_rayeshcore\course_jobs;
use local_rayeshcore\processing_client;
use local_rayeshcore\release_authorization;
use local_rayeshcore\restore_links;
use local_rayeshcore\source_lifecycle;
use local_rayeshcore\source_registry;

define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    throw new RuntimeException('Run this fixture only in the isolated Rayesh qualification instance.');
}
$processingurl = getenv('RAYESH_FIXTURE_PROCESSING_URL');
$processingsecret = getenv('RAYESH_FIXTURE_PROCESSING_SECRET');
if ($processingurl && $processingsecret && parse_url($processingurl, PHP_URL_HOST) === 'host.docker.internal') {
    $CFG->forced_plugin_settings['local_rayeshcore']['processing_endpoint'] = $processingurl;
    $CFG->forced_plugin_settings['local_rayeshcore']['processing_secret'] = $processingsecret;
    $bridge = gethostbyname('host.docker.internal');
    if (!filter_var($bridge, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        throw new RuntimeException('The local processing test bridge did not resolve.');
    }
    $octets = explode('.', $bridge);
    $cidr = $octets[0] . '.' . $octets[1] . '.0.0/16';
    $CFG->curlsecurityblockedhosts = implode("\n", array_diff(explode("\n", $CFG->curlsecurityblockedhosts ?? ''), [$cidr]));
    $CFG->curlsecurityallowedport .= "\n" . parse_url($processingurl, PHP_URL_PORT);
} else {
    $processingurl = null;
}

/** Fail the fixture with the specific invariant that was lost. */
function verify_course_restore(bool $satisfied, string $message): void {
    if (!$satisfied) {
        throw new RuntimeException($message);
    }
}

/** Read the real native question pin and chosen user-data restore outcome. */
function native_restore_snapshot(int $courseid, int $quizid, int $studentid): array {
    global $DB;

    $quiz = $DB->get_record('quiz', ['id' => $quizid, 'course' => $courseid], '*', MUST_EXIST);
    $cm = get_coursemodule_from_instance('quiz', $quiz->id, $courseid, false, MUST_EXIST);
    $slot = $DB->get_record('quiz_slots', ['quizid' => $quizid, 'slot' => 1], '*', MUST_EXIST);
    $reference = $DB->get_record('question_references', [
        'component' => 'mod_quiz', 'questionarea' => 'slot', 'usingcontextid' => context_module::instance($cm->id)->id,
        'itemid' => $slot->id,
    ], '*', MUST_EXIST);
    $version = $DB->get_record('question_versions', [
        'questionbankentryid' => $reference->questionbankentryid, 'version' => $reference->version,
    ], '*', MUST_EXIST);
    $question = $DB->get_record('question', ['id' => $version->questionid], '*', MUST_EXIST);
    $entry = $DB->get_record('question_bank_entries', ['id' => $reference->questionbankentryid], '*', MUST_EXIST);
    $category = $DB->get_record('question_categories', ['id' => $entry->questioncategoryid], '*', MUST_EXIST);
    $context = context::instance_by_id($category->contextid, MUST_EXIST);
    $bank = get_coursemodule_from_id('qbank', $context->instanceid, $courseid, false, MUST_EXIST);
    $attempt = $DB->get_record('quiz_attempts', ['quiz' => $quizid, 'userid' => $studentid, 'preview' => 0]);
    $gradeitem = $DB->get_record('grade_items', [
        'courseid' => $courseid, 'itemtype' => 'mod', 'itemmodule' => 'quiz', 'iteminstance' => $quizid,
    ], 'id', MUST_EXIST);
    $quizgrade = $DB->get_field('quiz_grades', 'grade', ['quiz' => $quizid, 'userid' => $studentid]);
    $bookgrade = $DB->get_field('grade_grades', 'finalgrade', ['itemid' => $gradeitem->id, 'userid' => $studentid]);
    if ($attempt) {
        $attemptquestion = $DB->get_field('question_attempts', 'questionid', [
            'questionusageid' => $attempt->uniqueid, 'slot' => 1,
        ], MUST_EXIST);
        verify_course_restore((int) $attemptquestion === (int) $question->id, 'The native attempt no longer uses the pinned question.');
    }
    return [
        'ids' => [(int) $cm->id, $quizid, (int) $bank->id, (int) $entry->id, (int) $question->id],
        'question' => [$question->qtype, $question->questiontext, (int) $reference->version, (float) $slot->maxmark],
        'attempt' => $attempt ? [(int) $attempt->id, $attempt->state, (float) $attempt->sumgrades] : null,
        'quizgrade' => $quizgrade === false ? null : (float) $quizgrade,
        'bookgrade' => $bookgrade === false ? null : (float) $bookgrade,
    ];
}

/** Restore an archive through Moodle using a fresh controller and extraction directory each time. */
function restore_fixture_archive(string $archive, int $courseid, int $adminid): void {
    $directory = restore_controller::get_tempdir_name(SITEID, $adminid);
    $path = make_backup_temp_directory($directory);
    $restore = null;
    try {
        $packer = get_file_packer('application/vnd.moodle.backup');
        verify_course_restore((bool) $packer->extract_to_pathname($archive, $path), 'Moodle did not extract the synthetic backup.');
        $restore = new restore_controller($directory, $courseid, backup::INTERACTIVE_NO, backup::MODE_GENERAL, $adminid,
            backup::TARGET_NEW_COURSE);
        $restore->execute_precheck();
        $precheck = $restore->get_precheck_results();
        verify_course_restore(empty($precheck['errors']), 'Moodle rejected native prechecks for the synthetic restore.');
        $restore->execute_plan();
    } finally {
        if ($restore) {
            $restore->destroy();
        }
        fulldelete($path);
    }
}

/** Save a Moodle archive with the requested user-data and activity settings. */
function save_fixture_archive(int $courseid, int $adminid, string $archive, bool $users, ?int $excludedcmid = null): void {
    $backup = new backup_controller(backup::TYPE_1COURSE, $courseid, backup::FORMAT_MOODLE, backup::INTERACTIVE_YES,
        backup::MODE_GENERAL, $adminid);
    try {
        $plan = $backup->get_plan();
        $plan->get_setting('users')->set_value($users);
        if ($excludedcmid !== null) {
            $plan->get_setting('resource_' . $excludedcmid . '_included')->set_value(false);
        }
        $backup->finish_ui();
        $backup->execute_plan();
        $stored = $backup->get_results()['backup_destination'] ?? null;
        try {
            verify_course_restore(
                $stored && $stored->copy_content_to($archive),
                'Moodle did not write the synthetic course archive.',
            );
        } finally {
            if ($stored instanceof stored_file) {
                $stored->delete();
            }
        }
    } finally {
        $backup->destroy();
    }
}

$generator = \core\test\testing_util::get_data_generator();
$admin = get_admin();
\core\session\manager::set_user($admin);
$suffix = bin2hex(random_bytes(5));
$course = $generator->create_course(['shortname' => 'rayesh-restore-' . $suffix]);
$teacher = $generator->create_user(['username' => 'rayesh-restore-teacher-' . $suffix]);
$destinationteacher = $generator->create_user(['username' => 'rayesh-restore-reviewer-' . $suffix]);
$student = $generator->create_user(['username' => 'rayesh-restore-student-' . $suffix]);
$fixturecourses = [(int) $course->id];
$archive = make_request_directory() . '/rayesh-course.mbz';
$remotejob = $origin = null;

try {
    $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
    $generator->enrol_user($student->id, $course->id, 'student');
    $resource = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => 'restored-notes.txt']);
    $excluded = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => 'excluded-notes.txt']);
    $retired = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => 'withdrawn-notes.txt']);
    $file = static function (stdClass $module, string $name): stored_file {
        return get_file_storage()->get_file(
            context_module::instance($module->cmid)->id, 'mod_resource', 'content', 0, '/', $name,
        );
    };
    $notes = $file($resource, 'restored-notes.txt');
    $excludednotes = $file($excluded, 'excluded-notes.txt');
    $bank = \core_question\local\bank\question_bank_helper::create_default_open_instance($course, 'Restore question bank');
    question_get_default_category(context_module::instance($bank->id)->id, true);
    $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 1], 'id', MUST_EXIST);

    \core\session\manager::set_user($teacher);
    $source = source_registry::register($course->id, $resource->cmid, $notes->get_id());
    $missingsource = source_registry::register($course->id, $excluded->cmid, $excludednotes->get_id());
    $withdrawn = source_registry::register($course->id, $retired->cmid, $file($retired, 'withdrawn-notes.txt')->get_id());
    source_lifecycle::withdraw($course->id, $withdrawn->id);
    $private = 'Private authoring text for ' . $suffix;
    $package = artifact_registry::create_package($course->id, 'Fixture learning package', $private);
    $create_draft = static function (string $title, string $text) use ($course, $package, $source, $notes): stdClass {
        $artifact = artifact_registry::create_artifact($course->id, $package->id, 'quiz', $title);
        return artifact_registry::add_revision($course->id, $artifact->id, [
            'kind' => 'quiz_draft', 'sourceRevisionId' => (int) $source->id,
            'questions' => [[
                'qtype' => 'truefalse', 'name' => $title, 'questiontext' => $text,
                'generalfeedback' => '', 'mark' => 1.0, 'defaultmark' => 1.0, 'correctanswer' => true,
                'feedbacktrue' => '', 'feedbackfalse' => '',
                'evidence' => ['sourceRevisionId' => (int) $source->id, 'quote' => $notes->get_content()],
            ]],
        ], [(int) $source->id]);
    };
    $published = $create_draft('Native graded question', 'Two plus two equals four.');
    release_authorization::approve($course->id, $published->id, $published->contenthash);
    $authorization = release_authorization::authorize($course->id, $published->id, [
        'title' => 'Native restored assessment', 'sectionid' => (int) $section->id, 'bankcmid' => (int) $bank->id,
        'purpose' => 'graded', 'groupid' => 0, 'timeopen' => 0, 'timeclose' => 0, 'timelimit' => 0,
        'attempts' => 1, 'grade' => 10,
    ]);
    $publication = quiz_publication::publish($course->id, $authorization->id);
    $unpublished = $create_draft('Private unpublished question', $private);
    $approval = release_authorization::approve($course->id, $unpublished->id, $unpublished->contenthash);
    $submission = bin2hex(random_bytes(24));
    $jobid = course_jobs::enqueue($course->id, $source->id, $submission, $package->id, [
        'title' => 'Pending original generation', 'language' => 'en', 'count' => 1, 'types' => ['truefalse'],
    ]);
    $DB->set_field('local_rayeshcore_jobs', 'nextdispatch', time() + HOURSECS, ['id' => $jobid]);
    $job = $DB->get_record('local_rayeshcore_jobs', ['id' => $jobid], '*', MUST_EXIST);
    if ($processingurl) {
        $origin = processing_client::installation_id();
        $configuration = json_decode($job->configuration, true, flags: JSON_THROW_ON_ERROR);
        $remotejob = processing_client::submit($course->id, 'quiz', [
            'kind' => 'quiz_draft', 'sourceRevisionId' => (int) $source->id,
            'fingerprint' => $source->fingerprint, 'text' => $notes->get_content(),
        ] + array_intersect_key($configuration, array_flip(['language', 'count', 'types', 'objective', 'variant'])),
            $job->requestkey, $origin);
        $DB->update_record('local_rayeshcore_jobs', (object) [
            'id' => $job->id, 'backendid' => $remotejob['id'], 'processingorigin' => $origin, 'state' => 'queued']);
    }

    \core\session\manager::set_user($student);
    $attempt = $generator->get_plugin_generator('mod_quiz')->create_attempt($publication->nativeinstanceid, $student->id);
    $attemptobject = \mod_quiz\quiz_attempt::create($attempt->id);
    $question = $attemptobject->get_question_attempt(1);
    $attemptobject->process_submitted_actions(time(), false, [
        $question->get_control_field_name('sequencecheck') => (string) $question->get_sequence_check_count(),
        $question->get_qt_field_name('answer') => '1',
    ]);
    $attemptobject->process_submit(time(), false);
    $attemptobject->process_grade_submission(time());
    $original = native_restore_snapshot($course->id, $publication->nativeinstanceid, $student->id);
    verify_course_restore($original['quizgrade'] === 10.0 && $original['bookgrade'] === 10.0, 'Original grades must be valid.');

    \core\session\manager::set_user($admin);
    save_fixture_archive($course->id, $admin->id, $archive, true, $excluded->cmid);

    $restored = [];
    foreach (['first', 'repeat'] as $copy) {
        $destinationid = restore_dbops::create_new_course('Synthetic restore ' . $copy, "rayesh-restore-$copy-$suffix", $course->category);
        $fixturecourses[] = (int) $destinationid;
        restore_fixture_archive($archive, $destinationid, $admin->id);
        $restoredquiz = $DB->get_record('quiz', ['course' => $destinationid, 'name' => 'Native restored assessment'], 'id', MUST_EXIST);
        $native = native_restore_snapshot($destinationid, $restoredquiz->id, $student->id);
        verify_course_restore(count(array_filter($native['ids'], static fn(int $id, int $i): bool => $id !== $original['ids'][$i],
            ARRAY_FILTER_USE_BOTH)) === count($original['ids']), 'Restore reused an original native identity.');
        verify_course_restore($native['attempt'][0] !== $original['attempt'][0] && array_slice($native['attempt'], 1) === array_slice($original['attempt'], 1)
            && $native['question'] === $original['question'] && $native['quizgrade'] === 10.0 && $native['bookgrade'] === 10.0,
            'Moodle did not preserve the native attempt, pin and grades while remapping the course.');
        $restored[$copy] = [$destinationid, $native];
    }
    $surveyed = [];
    foreach ($restored as [$destinationid, $native]) {
        foreach (['local_rayeshcore_jobs', 'local_rayeshcore_packages', 'local_rayeshcore_source_revs'] as $table) {
            verify_course_restore(!$DB->record_exists($table, ['courseid' => $destinationid]),
                'Restore copied original drafts, jobs, or automatically active sources into the destination.');
        }
        $generator->enrol_user($destinationteacher->id, $destinationid, 'editingteacher');
        \core\session\manager::set_user($destinationteacher);
        $links = restore_links::list_for_course($destinationid);
        $bystatus = array_column($links, null, 'status');
        verify_course_restore(count($links) === 4
            && isset($bystatus['pending'], $bystatus['unresolved'], $bystatus['mapped'], $bystatus['withdrawn']),
            'Restore must map available resources and the native Quiz while keeping omitted and withdrawn sources inactive.');
        verify_course_restore($bystatus['mapped']->kind === 'publication' && (int) $bystatus['mapped']->cmid === $native['ids'][0]
            && (int) $bystatus['mapped']->instanceid === $native['ids'][1]
            && !$bystatus['unresolved']->cmid && !$bystatus['pending']->sourceid,
            'A restore reference points outside its mapped native Quiz or reuses an active original Source Revision.');
        $pending = $bystatus['pending'];
        \core\session\manager::set_user($student);
        try {
            restore_links::register_source($destinationid, $pending->id);
            throw new RuntimeException('An enrolled learner reauthorized a restored source.');
        } catch (moodle_exception $exception) {
            verify_course_restore($exception->errorcode === 'nopermissions', 'The learner rejection did not come from Moodle access.');
        }
        \core\session\manager::set_user($destinationteacher);
        // Model a previously unresolved mapping whose exact native File is available again.
        $DB->set_field('local_rayeshcore_restore_links', 'status', 'unresolved', ['id' => $pending->id]);
        $registered = restore_links::register_source($destinationid, $pending->id);
        verify_course_restore((int) $registered->courseid === (int) $destinationid && (int) $registered->id !== (int) $source->id
            && $registered->fingerprint === $source->fingerprint
            && (int) restore_links::register_source($destinationid, $bystatus['pending']->id)->id === (int) $registered->id,
            'Authorized destination registration failed or did not return the same fresh Source Revision on retry.');
        $surveyed[] = (int) $registered->id;
        \core\session\manager::set_user($admin);
        if ($remotejob) {
            $usage = processing_client::operations($destinationid);
            verify_course_restore(array_sum(array_column($usage['workloads'], 'admitted24h')) === 0,
                'The restored course inherited original processing work.');
        }
    }
    verify_course_restore(count(array_unique($surveyed)) === count($restored)
        && $DB->record_exists('local_rayeshcore_jobs', ['id' => $job->id, 'requestkey' => $job->requestkey])
        && $DB->record_exists('local_rayeshcore_approvals', ['id' => $approval->id])
        && $DB->record_exists('local_rayeshcore_source_revs', ['id' => $missingsource->id, 'courseid' => $course->id]),
        'The isolated restores share Source IDs or changed records in the original course.');
    if ($remotejob) {
        verify_course_restore(processing_client::status($remotejob['id'], $origin)['courseId'] === (string) $course->id,
            'Restore changed the course binding for the original processing job.');
    }

    // Verify that a subsequent backup carries only scoped mappings and respects the no-user-data choice.
    [$firstdestination] = $restored['first'];
    restore_links::stage($firstdestination, 'fixture-unresolved-publications', [
        ['kind' => 'publication', 'data' => ['id' => 101, 'cmid' => null]],
        ['kind' => 'publication', 'data' => ['id' => 102, 'cmid' => null]],
    ]);
    $chainarchive = make_request_directory() . '/rayesh-course-no-users.mbz';
    save_fixture_archive($firstdestination, $admin->id, $chainarchive, false);
    $chain = restore_dbops::create_new_course('Synthetic chained restore', "rayesh-restore-chain-$suffix", $course->category);
    $fixturecourses[] = (int) $chain;
    restore_fixture_archive($chainarchive, $chain, $admin->id);
    $chainquiz = $DB->get_record('quiz', ['course' => $chain, 'name' => 'Native restored assessment'], 'id', MUST_EXIST);
    $chainnative = native_restore_snapshot($chain, $chainquiz->id, $student->id);
    verify_course_restore($chainnative['question'] === $original['question'] && $chainnative['attempt'] === null
        && $chainnative['quizgrade'] === null && $chainnative['bookgrade'] === null,
        'Backup without users must retain the native question pin and omit attempts and grades.');
    $generator->enrol_user($destinationteacher->id, $chain, 'editingteacher');
    \core\session\manager::set_user($destinationteacher);
    $chainlinks = restore_links::list_for_course($chain);
    $states = array_map(static fn(stdClass $row): string => $row->kind . '=' . $row->status, $chainlinks);
    sort($states);
    $expectedstates = ['publication=mapped', 'publication=unresolved', 'publication=unresolved',
        'source=pending', 'source=unresolved', 'source=withdrawn'];
    verify_course_restore($states === $expectedstates, 'The chained restore lost a source restriction or native pointer.');
    $archivedwithdrawal = array_column($chainlinks, null, 'status')['withdrawn'];
    $archivedfile = get_file_storage()->get_file(
        context_module::instance($archivedwithdrawal->cmid)->id, 'mod_resource', 'content', 0, '/', 'withdrawn-notes.txt',
    );
    try {
        source_registry::register($chain, $archivedwithdrawal->cmid, $archivedfile->get_id());
        throw new RuntimeException('Ordinary Source registration revived an original withdrawal.');
    } catch (moodle_exception $exception) {
        verify_course_restore($exception->errorcode === 'sourcewithdrawn', 'Expected the restored Source withdrawal guard.');
    }
    \core\session\manager::set_user($admin);
    verify_course_restore(delete_course(get_course($chain), false)
        && !$DB->record_exists('local_rayeshcore_restore_links', ['courseid' => $chain]),
        'Native course deletion did not remove the restored mapping metadata.');
    $fixturecourses = array_values(array_filter($fixturecourses, static fn(int $id): bool => $id !== (int) $chain));
    echo "Isolated Moodle course restore fixture passed.\n";
} finally {
    \core\session\manager::set_user($admin);
    if ($remotejob) {
        processing_client::erase_submission($job->requestkey, $origin);
    }
    foreach (array_reverse($fixturecourses) as $fixturecourseid) {
        $DB->delete_records('local_rayeshcore_jobs', ['courseid' => $fixturecourseid]);
        $packages = $DB->get_records('local_rayeshcore_packages', ['courseid' => $fixturecourseid], '', 'id');
        foreach ($packages as $node) {
            foreach ($DB->get_records('local_rayeshcore_artifacts', ['packageid' => $node->id], '', 'id') as $artifact) {
                foreach ($DB->get_records('local_rayeshcore_artifact_revs', ['artifactid' => $artifact->id], '', 'id') as $revision) {
                    $DB->delete_records('local_rayeshcore_publications', ['revisionid' => $revision->id]);
                    $DB->delete_records('local_rayeshcore_source_links', ['revisionid' => $revision->id]);
                    foreach ($DB->get_records('local_rayeshcore_approvals', ['revisionid' => $revision->id], '', 'id') as $receipt) {
                        $DB->delete_records('local_rayeshcore_release_auths', ['approvalid' => $receipt->id]);
                    }
                    $DB->delete_records('local_rayeshcore_approvals', ['revisionid' => $revision->id]);
                }
                $DB->delete_records('local_rayeshcore_artifact_revs', ['artifactid' => $artifact->id]);
            }
            $DB->delete_records('local_rayeshcore_artifacts', ['packageid' => $node->id]);
        }
        $DB->delete_records('local_rayeshcore_packages', ['courseid' => $fixturecourseid]);
        $DB->delete_records('local_rayeshcore_source_revs', ['courseid' => $fixturecourseid]);
        delete_course(get_course($fixturecourseid), false);
    }
    foreach ([$teacher, $destinationteacher, $student] as $user) {
        delete_user($user);
    }
}
