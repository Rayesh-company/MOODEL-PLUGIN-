<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_aiquizgen\quiz_builder;
use local_aiquizgen\quiz_publication;
use local_aiquizgen\privacy\provider as legacy_privacy;
use local_rayeshcore\artifact_registry;
use local_rayeshcore\privacy\provider as core_privacy;
use local_rayeshcore\release_authorization;
use local_rayeshcore\source_registry;

define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/questionlib.php');

if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    throw new RuntimeException('Run this fixture only in the isolated Rayesh qualification instance.');
}
if (!class_exists(legacy_privacy::class) || !class_exists(core_privacy::class)) {
    throw new RuntimeException('The Rayesh plugins must register Moodle Privacy providers.');
}
$CFG->forced_plugin_settings['tool_recyclebin']['coursebinenable'] = 0;

$generator = \core\test\testing_util::get_data_generator();
$admin = get_admin();
\core\session\manager::set_user($admin);
$suffix = bin2hex(random_bytes(5));
$course = $generator->create_course(['shortname' => 'rayesh-privacy-' . $suffix]);
$othercourse = $generator->create_course(['shortname' => 'rayesh-privacy-other-' . $suffix]);
$author = $generator->create_user(['username' => 'rayesh-privacy-author-' . $suffix]);
$teacher = $generator->create_user(['username' => 'rayesh-privacy-teacher-' . $suffix]);
$student = $generator->create_user(['username' => 'rayesh-privacy-student-' . $suffix]);
$context = context_course::instance($course->id);
$othercontext = context_course::instance($othercourse->id);
$requestkey = bin2hex(random_bytes(24));

try {
    $generator->enrol_user($author->id, $course->id, 'editingteacher');
    $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
    $generator->enrol_user($student->id, $course->id, 'student');
    $generator->enrol_user($author->id, $othercourse->id, 'editingteacher');
    $quiz = $generator->create_module('quiz', ['course' => $course->id, 'name' => 'Native records retained']);
    $resource = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => 'fixture.txt']);
    $file = get_file_storage()->get_file(
        context_module::instance($resource->cmid)->id, 'mod_resource', 'content', 0, '/', 'fixture.txt',
    );
    $bank = \core_question\local\bank\question_bank_helper::create_default_open_instance($course, 'Privacy fixture bank');
    question_get_default_category(context_module::instance($bank->id)->id, true);
    $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 1], 'id', MUST_EXIST);
    $legacy = static function (int $courseid, int $userid, string $prompt, ?int $quizid = null) use ($DB): int {
        $now = time();
        return (int) $DB->insert_record('local_aiquizgen_sessions', [
            'courseid' => $courseid, 'userid' => $userid, 'prompt' => $prompt, 'difficulty' => 'standard',
            'qtypes' => 'essay', 'targetqcount' => 1, 'status' => $quizid === null ? 'ready' : 'published',
            'quizid' => $quizid, 'timecreated' => $now, 'timemodified' => $now,
        ]);
    };
    $session = $legacy($course->id, $author->id, 'Privacy fixture personal legacy prompt', $quiz->id);
    $peer = $legacy($course->id, $teacher->id, 'Privacy fixture peer legacy prompt');
    $other = $legacy($othercourse->id, $author->id, 'Privacy fixture different-course prompt');
    $DB->insert_record('local_aiquizgen_questions', [
        'sessionid' => $session, 'qtype' => 'essay', 'questiontext' => 'Privacy fixture personal legacy question',
        'questiondata' => '{}', 'timecreated' => time(), 'timemodified' => time(),
    ]);
    \local_rayeshcore\legacy_quiz_import::run();
    \core\session\manager::set_user($author);
    $package = artifact_registry::create_package($course->id, 'Privacy fixture personal package', 'Personal objective');
    $artifact = artifact_registry::create_artifact($course->id, $package->id, 'quiz', 'Privacy fixture personal draft');
    $revision = artifact_registry::add_revision($course->id, $artifact->id, ['text' => 'Privacy fixture personal revision']);
    $otherpackage = artifact_registry::create_package($othercourse->id, 'Privacy fixture other-course package');
    $source = source_registry::register($course->id, $resource->cmid, $file->get_id());
    $jobid = $DB->insert_record('local_rayeshcore_jobs', (object) [
        'courseid' => $course->id, 'userid' => $author->id, 'sourceid' => $source->id, 'packageid' => $package->id,
        'configuration' => '{"objective":"Privacy fixture personal processing input"}', 'requestkey' => $requestkey,
        'state' => 'pending', 'nextdispatch' => time(), 'timecreated' => time(), 'timemodified' => time(),
    ]);
    \core\session\manager::set_user($teacher);
    $sharedrevision = artifact_registry::add_revision($course->id, $artifact->id, ['text' => 'Privacy fixture shared peer revision']);
    $assessment = artifact_registry::create_artifact($course->id, $package->id, 'quiz', 'Shared assessment for Privacy fixture');
    $assessmentrevision = artifact_registry::add_revision($course->id, $assessment->id, [
        'kind' => 'quiz_draft', 'sourceRevisionId' => (int) $source->id,
        'questions' => [[
            'qtype' => 'truefalse', 'name' => 'Native Privacy fixture question', 'questiontext' => 'Two plus two equals four.',
            'generalfeedback' => '', 'mark' => 1.0, 'defaultmark' => 1.0,
            'correctanswer' => true, 'feedbacktrue' => '', 'feedbackfalse' => '',
            'evidence' => ['sourceRevisionId' => (int) $source->id, 'quote' => $file->get_content()],
        ]],
    ], [(int) $source->id]);
    \core\session\manager::set_user($author);
    $approval = release_authorization::approve($course->id, $assessmentrevision->id, $assessmentrevision->contenthash);
    $authorization = release_authorization::authorize($course->id, $assessmentrevision->id, [
        'title' => 'Native Privacy fixture graded quiz', 'sectionid' => (int) $section->id, 'bankcmid' => (int) $bank->id,
        'purpose' => 'graded', 'groupid' => 0, 'timeopen' => 0, 'timeclose' => 0, 'timelimit' => 0,
        'attempts' => 1, 'grade' => 10,
    ]);
    $publication = quiz_publication::publish($course->id, $authorization->id);
    $stage = static function (string $title) use ($DB, $course, $package, $source, $assessmentrevision, $section, $bank): array {
        $draft = json_decode($assessmentrevision->payloadjson, true, flags: JSON_THROW_ON_ERROR);
        $draft['questions'][0]['name'] = $title;
        $artifact = artifact_registry::create_artifact($course->id, $package->id, 'quiz', $title);
        $revision = artifact_registry::add_revision($course->id, $artifact->id, $draft, [(int) $source->id]);
        release_authorization::approve($course->id, $revision->id, $revision->contenthash);
        $authorization = release_authorization::authorize($course->id, $revision->id, [
            'title' => $title, 'sectionid' => (int) $section->id, 'bankcmid' => (int) $bank->id,
            'purpose' => 'practice', 'groupid' => 0, 'timeopen' => 0, 'timeclose' => 0, 'timelimit' => 0,
            'attempts' => 1, 'grade' => 0,
        ]);
        $receipt = quiz_publication::publish($course->id, $authorization->id, activate: false);
        $questionid = $DB->get_field('question', 'id', ['name' => $title], MUST_EXIST);
        return [$receipt, $questionid];
    };
    [$cleanstage, $cleanstagequestion] = $stage('Unchanged stage ' . $suffix);
    [$editedstage, $editedstagequestion] = $stage('Independently edited stage ' . $suffix);
    [$usedstage, $usedstagequestion] = $stage('Independently used stage ' . $suffix);
    [$reusedstage, $reusedstagequestion] = $stage('Independently reused question ' . $suffix);
    $peerquiz = quiz_builder::create_quiz_with_questions($course->id, 'Native quiz reusing staged question', [$reusedstagequestion]);
    $DB->set_field('quiz', 'intro', 'Native teacher edit outside the original stage.', ['id' => $editedstage->nativeinstanceid]);
    set_coursemodule_visible($usedstage->nativecmid, 1);
    \core\session\manager::set_user($student);
    $attempt = $generator->get_plugin_generator('mod_quiz')->create_attempt($publication->nativeinstanceid, $student->id);
    $attemptobject = \mod_quiz\quiz_attempt::create($attempt->id);
    $attemptquestion = $attemptobject->get_question_attempt(1);
    $attemptobject->process_submitted_actions(time(), false, [
        $attemptquestion->get_control_field_name('sequencecheck') => (string) $attemptquestion->get_sequence_check_count(),
        $attemptquestion->get_qt_field_name('answer') => '1',
    ]);
    $attemptobject->process_submit(time(), false);
    $attemptobject->process_grade_submission(time());
    $records = static function () use ($DB, $course, $student, $publication, $attempt, $attemptquestion): array {
        $quizid = $publication->nativeinstanceid;
        $gradeitem = $DB->get_record('grade_items', [
            'courseid' => $course->id, 'itemtype' => 'mod', 'itemmodule' => 'quiz', 'iteminstance' => $quizid,
        ], '*', MUST_EXIST);
        return [
            $DB->get_record('quiz', ['id' => $quizid], '*', MUST_EXIST),
            $DB->get_record('question', ['id' => $attemptquestion->get_question_id()], '*', MUST_EXIST),
            $DB->get_record('quiz_attempts', ['id' => $attempt->id, 'state' => 'finished'], '*', MUST_EXIST),
            $DB->get_record('quiz_grades', ['quiz' => $quizid, 'userid' => $student->id], '*', MUST_EXIST),
            $DB->get_record('grade_grades', ['itemid' => $gradeitem->id, 'userid' => $student->id], '*', MUST_EXIST),
        ];
    };
    $nativebefore = $records();
    if ((float) $nativebefore[3]->grade !== 10.0 || (float) $nativebefore[4]->finalgrade !== 10.0) {
        throw new RuntimeException('The synthetic native attempt needs confirmed Quiz and Gradebook grades.');
    }
    \core\session\manager::set_user($admin);

    foreach (['local_aiquizgen' => legacy_privacy::class, 'local_rayeshcore' => core_privacy::class] as $component => $provider) {
        $contexts = array_map('intval', $provider::get_contexts_for_userid($author->id)->get_contextids());
        $users = new userlist($context, $component);
        $provider::get_users_in_context($users);
        $userids = array_map('intval', $users->get_userids());
        if (array_diff([(int) $context->id, (int) $othercontext->id], $contexts)
                || array_diff([(int) $author->id, (int) $teacher->id], $userids)) {
            throw new RuntimeException("$component did not discover both the approved contexts and course users.");
        }
        $provider::export_user_data(new approved_contextlist($author, $component, [$context->id]));
    }
    $export = new ZipArchive();
    if ($export->open(writer::with_context($context)->finalise_content()) !== true) {
        throw new RuntimeException('Moodle did not create an export archive.');
    }
    $data = '';
    for ($index = 0; $index < $export->numFiles; $index++) {
        if (str_ends_with($export->getNameIndex($index), '/data.json')) {
            $data .= $export->getFromIndex($index);
        }
    }
    $export->close();
    foreach (['personal legacy prompt', 'personal legacy question', 'personal package', 'personal revision', 'personal processing input'] as $value) {
        if (!str_contains($data, 'Privacy fixture ' . $value)) {
            throw new RuntimeException("The Moodle export did not include $value.");
        }
    }
    if (str_contains($data, 'different-course') || str_contains($data, 'other-course') || str_contains($data, 'peer')
            || str_contains($data, $requestkey)) {
        throw new RuntimeException('The Moodle export disclosed data outside subject and approved course.');
    }

    \core\session\manager::set_user($admin);
    legacy_privacy::delete_data_for_user(new approved_contextlist($author, 'local_aiquizgen', [$context->id]));
    core_privacy::delete_data_for_users(new approved_userlist($context, 'local_rayeshcore', [$author->id]));
    if ($DB->record_exists('local_aiquizgen_sessions', ['id' => $session])
            || $DB->record_exists('local_aiquizgen_questions', ['sessionid' => $session])
            || !$DB->record_exists('local_aiquizgen_sessions', ['id' => $peer])
            || !$DB->record_exists('local_aiquizgen_sessions', ['id' => $other])
            || $DB->record_exists('local_rayeshcore_artifact_revs', ['id' => $revision->id, 'createdby' => $author->id])
            || !$DB->record_exists('local_rayeshcore_artifact_revs', ['id' => $sharedrevision->id, 'createdby' => $teacher->id])
            || !$DB->record_exists('local_rayeshcore_packages', ['id' => $otherpackage->id, 'createdby' => $author->id])
            || !$DB->record_exists('local_rayeshcore_source_revs', ['id' => $source->id, 'registeredby' => 0])
            || !$DB->record_exists('local_rayeshcore_approvals', ['id' => $approval->id, 'approvedby' => 0])
            || !$DB->record_exists('local_rayeshcore_publications', ['id' => $publication->id, 'approvalid' => $approval->id])
            || $DB->record_exists('local_rayeshcore_release_auths', ['id' => $authorization->id])
            || $DB->record_exists('local_rayeshcore_jobs', ['id' => $jobid])
            || !$DB->record_exists('local_rayeshcore_erasure', ['requestkey' => $requestkey])
            || !$DB->record_exists('quiz', ['id' => $quiz->id, 'course' => $course->id])) {
        throw new RuntimeException('User erasure lost native or peer data, or kept erasable subject material.');
    }
    \core\session\manager::set_user($teacher);
    try {
        release_authorization::approve($course->id, $assessmentrevision->id, $assessmentrevision->contenthash);
        throw new RuntimeException('An anonymously retained Approval must not authorize duplicate publication.');
    } catch (moodle_exception $exception) {
        if ($exception->errorcode !== 'releaseunapproved') {
            throw $exception;
        }
    }
    \core\session\manager::set_user($admin);
    foreach (['local_aiquizgen' => legacy_privacy::class, 'local_rayeshcore' => core_privacy::class] as $component => $provider) {
        $provider::delete_data_for_all_users_in_context($context);
        $users = new userlist($context, $component);
        $provider::get_users_in_context($users);
        if ($users->get_userids()) {
            throw new RuntimeException("$component retained personal records after course erasure.");
        }
    }
    if ($records() != $nativebefore) {
        throw new RuntimeException('Rayesh privacy erasure altered the finished native attempt, question or grades.');
    }
    if ($DB->record_exists('quiz', ['id' => $cleanstage->nativeinstanceid])
            || $DB->record_exists('question', ['id' => $cleanstagequestion])
            || !$DB->record_exists('local_rayeshcore_publications', ['id' => $cleanstage->id, 'status' => 'privacy_erased'])
            || !$DB->record_exists('quiz', ['id' => $editedstage->nativeinstanceid])
            || !$DB->record_exists('question', ['id' => $editedstagequestion])
            || !$DB->record_exists('local_rayeshcore_publications', ['id' => $editedstage->id, 'status' => 'privacy_quarantined'])
            || !$DB->record_exists('quiz', ['id' => $usedstage->nativeinstanceid])
            || !$DB->record_exists('question', ['id' => $usedstagequestion])
            || !$DB->record_exists('local_rayeshcore_publications', ['id' => $usedstage->id, 'status' => 'privacy_preserved'])
            || !$DB->record_exists('quiz', ['id' => $peerquiz['quizid']])
            || !$DB->record_exists('question', ['id' => $reusedstagequestion])
            || !$DB->record_exists('local_rayeshcore_publications', ['id' => $reusedstage->id, 'status' => 'privacy_quarantined'])) {
        throw new RuntimeException('Erasure did not distinguish abandoned stage content from altered or released native records.');
    }
    echo "Moodle Privacy requests fixture passed.\n";
} finally {
    \core\session\manager::set_user($admin);
    $DB->delete_records('local_rayeshcore_erasure', ['requestkey' => $requestkey]);
    foreach ([$course, $othercourse] as $fixturecourse) {
        foreach ($DB->get_records('local_aiquizgen_sessions', ['courseid' => $fixturecourse->id], '', 'id') as $record) {
            $DB->delete_records('local_aiquizgen_questions', ['sessionid' => $record->id]);
        }
        $DB->delete_records('local_aiquizgen_sessions', ['courseid' => $fixturecourse->id]);
        foreach ($DB->get_records('local_rayeshcore_packages', ['courseid' => $fixturecourse->id], '', 'id') as $row) {
            foreach ($DB->get_records('local_rayeshcore_artifacts', ['packageid' => $row->id], '', 'id') as $item) {
                foreach ($DB->get_records('local_rayeshcore_artifact_revs', ['artifactid' => $item->id], '', 'id') as $rev) {
                    $DB->delete_records('local_rayeshcore_publications', ['revisionid' => $rev->id]);
                    $DB->delete_records('local_rayeshcore_source_links', ['revisionid' => $rev->id]);
                    $approval = $DB->get_record('local_rayeshcore_approvals', ['revisionid' => $rev->id], 'id');
                    if ($approval) {
                        $DB->delete_records('local_rayeshcore_release_auths', ['approvalid' => $approval->id]);
                        $DB->delete_records('local_rayeshcore_approvals', ['id' => $approval->id]);
                    }
                }
                $DB->delete_records('local_rayeshcore_artifact_revs', ['artifactid' => $item->id]);
            }
            $DB->delete_records('local_rayeshcore_artifacts', ['packageid' => $row->id]);
        }
        $DB->delete_records('local_rayeshcore_packages', ['courseid' => $fixturecourse->id]);
        $DB->delete_records('local_rayeshcore_jobs', ['courseid' => $fixturecourse->id]);
        $DB->delete_records('local_rayeshcore_source_revs', ['courseid' => $fixturecourse->id]);
        delete_course($fixturecourse, false);
    }
    delete_user($author);
    delete_user($teacher);
    delete_user($student);
}
