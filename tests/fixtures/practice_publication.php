<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

if (PHP_SAPI !== 'cli') {
    exit(1);
}
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/questionlib.php');

use local_aiquizgen\quiz_publication;
use local_rayeshcore\artifact_registry;
use local_rayeshcore\release_authorization;
use local_rayeshcore\source_registry;

if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    throw new RuntimeException('Run this fixture only in the isolated Rayesh qualification instance.');
}

$generator = \core\test\testing_util::get_data_generator();
$admin = get_admin();
\core\session\manager::set_user($admin);
$suffix = bin2hex(random_bytes(5));
$course = $generator->create_course(['shortname' => 'rayesh-practice-' . $suffix]);
$teacher = $generator->create_user(['username' => 'rayesh-publisher-' . $suffix]);
$student = $generator->create_user(['username' => 'rayesh-attempt-' . $suffix]);
$generator->enrol_user($teacher->id, $course->id, 'editingteacher');
$generator->enrol_user($student->id, $course->id, 'student');

try {
    $module = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => 'fixture.txt']);
    $context = context_module::instance($module->cmid);
    $file = get_file_storage()->get_file($context->id, 'mod_resource', 'content', 0, '/', 'fixture.txt');
    $bank = \core_question\local\bank\question_bank_helper::create_default_open_instance($course, 'Practice question bank');
    question_get_default_category(context_module::instance($bank->id)->id, true);
    $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 1], '*', MUST_EXIST);
    \core\session\manager::set_user($teacher);
    $source = source_registry::register($course->id, $module->cmid, $file->get_id());
    $package = artifact_registry::create_package($course->id, 'Practice package');
    $artifact = artifact_registry::create_artifact($course->id, $package->id, 'quiz', 'Practice draft');
    $questiontext = 'Compare x < y and y > x.';
    $evidence = ['sourceRevisionId' => (int) $source->id, 'quote' => $file->get_content()];
    $shortanswers = ['x*y', 'm\*n'];
    $revision = artifact_registry::add_revision($course->id, $artifact->id, [
        'kind' => 'quiz_draft', 'sourceRevisionId' => (int) $source->id,
        'questions' => [[
            'qtype' => 'truefalse', 'name' => 'Practice question', 'questiontext' => $questiontext,
            'generalfeedback' => 'Check the referenced passage.', 'mark' => 2.5, 'defaultmark' => 2.5,
            'correctanswer' => true, 'feedbacktrue' => 'Correct.', 'feedbackfalse' => 'Review the comparison.',
            'evidence' => $evidence,
        ], [
            'qtype' => 'shortanswer', 'name' => 'Literal operators', 'questiontext' => 'Enter the approved operators.',
            'generalfeedback' => '', 'mark' => 1.5, 'defaultmark' => 1.5,
            'acceptedanswers' => $shortanswers, 'evidence' => $evidence,
        ]],
    ], [(int) $source->id]);
    $approval = release_authorization::approve($course->id, $revision->id, $revision->contenthash);
    $settings = [
        'title' => 'Approved practice quiz', 'sectionid' => (int) $section->id, 'bankcmid' => (int) $bank->id,
        'purpose' => 'practice', 'groupid' => 0, 'timeopen' => 0, 'timeclose' => 0, 'timelimit' => 0,
        'attempts' => 1, 'grade' => 0, 'feedback' => 'after_attempt',
    ];
    $authorization = release_authorization::authorize($course->id, $revision->id, $settings);
    $hidden = quiz_publication::publish($course->id, $authorization->id, activate: false);
    $cm = get_coursemodule_from_id('quiz', $hidden->nativecmid, $course->id, false, MUST_EXIST);
    $hiddenslot = $DB->get_record('quiz_slots', ['quizid' => $hidden->nativeinstanceid, 'slot' => 1], '*', MUST_EXIST);
    $savedquestion = $DB->get_record('question', ['name' => 'Practice question', 'createdby' => $teacher->id], '*', MUST_EXIST);
    if ($cm->visible || $hidden->status !== 'publishing_hidden' || (float) $hiddenslot->maxmark !== 2.5
            || (int) $savedquestion->questiontextformat !== (int) FORMAT_PLAIN || $savedquestion->questiontext !== $questiontext) {
        throw new RuntimeException(sprintf(
            'Incomplete hidden receipt (visibility %s, status %s, slot mark %s, format %s, exact text %s).',
            $cm->visible, $hidden->status, $hiddenslot->maxmark, $savedquestion->questiontextformat,
            (int) ($savedquestion->questiontext === $questiontext),
        ));
    }
    $receipt = quiz_publication::publish($course->id, $authorization->id);
    $repeat = quiz_publication::publish($course->id, $authorization->id);
    if ($receipt->status !== 'published' || (int) $receipt->approvalid !== (int) $approval->id
            || (int) $repeat->nativecmid !== (int) $receipt->nativecmid || (int) $hidden->nativecmid !== (int) $receipt->nativecmid
            || $DB->count_records('quiz', ['course' => $course->id]) !== 1) {
        throw new RuntimeException('The exact approved practice quiz was not published once.');
    }

    $quiz = $DB->get_record('quiz', ['id' => $receipt->nativeinstanceid], '*', MUST_EXIST);
    $modulecontext = context_module::instance($receipt->nativecmid);
    $slot = $DB->get_record('quiz_slots', ['quizid' => $quiz->id, 'slot' => 1], '*', MUST_EXIST);
    $reference = $DB->get_record('question_references', [
        'component' => 'mod_quiz', 'questionarea' => 'slot', 'itemid' => $slot->id, 'usingcontextid' => $modulecontext->id,
    ], '*', MUST_EXIST);
    $version = $DB->get_record('question_versions', [
        'questionbankentryid' => $reference->questionbankentryid, 'version' => $reference->version,
    ], '*', MUST_EXIST);
    $question = $DB->get_record('question', ['id' => $version->questionid], '*', MUST_EXIST);
    if ((float) $quiz->grade !== 0.0 || (float) $slot->maxmark !== 2.5 || $question->questiontext !== $questiontext
            || (int) $question->questiontextformat !== (int) FORMAT_PLAIN || !(int) $reference->version
            || !(int) $quiz->reviewrightanswer) {
        throw new RuntimeException('Practice grade, question format, pinned version or feedback was incorrect.');
    }

    \core\session\manager::set_user($student);
    if (!get_fast_modinfo($course->id, $student->id)->get_cm($receipt->nativecmid)->uservisible
            || !has_capability('mod/quiz:attempt', $modulecontext)) {
        throw new RuntimeException('The enrolled student cannot attempt the released practice quiz.');
    }
    $attempt = $generator->get_plugin_generator('mod_quiz')->create_attempt($quiz->id, $student->id);
    $instance = \mod_quiz\quiz_attempt::create($attempt->id);
    $nativequestion = $instance->get_question_attempt(1);
    $shortanswer = $instance->get_question_attempt(2)->get_question();
    $failures = [];
    foreach ([[$shortanswers[0], 1.0], [$shortanswers[1], 1.0], ['x plus y', 0.0], ['m*n', 0.0]] as [$answer, $expected]) {
        [$fraction] = $shortanswer->grade_response(['answer' => $answer]);
        if ((float) $fraction !== $expected) {
            $failures[] = 'Literal short answer scored incorrectly for ' . $answer;
        }
    }
    $instance->process_submitted_actions(time(), false, [
        $nativequestion->get_control_field_name('sequencecheck') => (string) $nativequestion->get_sequence_check_count(),
        $nativequestion->get_qt_field_name('answer') => '1',
    ]);
    $instance->process_submit(time(), false);
    $instance->process_grade_submission(time());
    $finished = $DB->get_record('quiz_attempts', ['id' => $attempt->id], '*', MUST_EXIST);
    $gradeitem = $DB->get_record('grade_items', [
        'courseid' => $course->id, 'itemtype' => 'mod', 'itemmodule' => 'quiz', 'iteminstance' => $quiz->id,
    ]);
    if ($finished->state !== 'finished' || (float) $finished->sumgrades !== 2.5
            || ($gradeitem && (int) $gradeitem->gradetype !== GRADE_TYPE_NONE)) {
        throw new RuntimeException('Practice failed to score the attempt independently of the official Gradebook.');
    }
    \core\session\manager::set_user($teacher);
    $settings['title'] = 'Question type disabled for native creation';
    $disabledrelease = release_authorization::authorize($course->id, $revision->id, $settings);
    $nativeconfig = question_bank::get_config();
    $nativeconfig->shortanswer_disabled = 1;
    try {
        if (question_bank::qtype_enabled('shortanswer')) {
            throw new RuntimeException('The fixture could not disable short-answer creation in its Moodle process.');
        }
        try {
            quiz_publication::publish($course->id, $disabledrelease->id);
            $failures[] = 'Publication accepted a disabled native question type.';
        } catch (moodle_exception $exception) {
            if ($exception->errorcode !== 'quizpublicationunsupportedtype') {
                throw $exception;
            }
        }
    } finally {
        unset($nativeconfig->shortanswer_disabled);
    }
    if ($DB->count_records('quiz', ['course' => $course->id]) !== 1) {
        $failures[] = 'Publication of a disabled question type left a new native quiz.';
    }
    if ($failures) {
        throw new RuntimeException(implode(PHP_EOL, $failures));
    }
    echo "Native practice Quiz publication fixture passed.\n";
} catch (Throwable $failure) {
    fwrite(STDERR, basename($failure->getFile()) . ':' . $failure->getLine() . ' ' . $failure->getMessage() . PHP_EOL);
    throw $failure;
} finally {
    \core\session\manager::set_user($admin);
    foreach ($DB->get_records('local_rayeshcore_packages', ['courseid' => $course->id], '', 'id') as $fixturepackage) {
        foreach ($DB->get_records('local_rayeshcore_artifacts', ['packageid' => $fixturepackage->id], '', 'id') as $fixtureartifact) {
            foreach ($DB->get_records('local_rayeshcore_artifact_revs', ['artifactid' => $fixtureartifact->id], '', 'id') as $fixture) {
                $DB->delete_records('local_rayeshcore_publications', ['revisionid' => $fixture->id]);
                $approvalid = $DB->get_field('local_rayeshcore_approvals', 'id', ['revisionid' => $fixture->id]);
                if ($approvalid) {
                    $DB->delete_records('local_rayeshcore_release_auths', ['approvalid' => $approvalid]);
                }
                $DB->delete_records('local_rayeshcore_approvals', ['revisionid' => $fixture->id]);
                $DB->delete_records('local_rayeshcore_artifact_revs', ['id' => $fixture->id]);
            }
            $DB->delete_records('local_rayeshcore_artifacts', ['id' => $fixtureartifact->id]);
        }
        $DB->delete_records('local_rayeshcore_packages', ['id' => $fixturepackage->id]);
    }
    $DB->delete_records_select('local_rayeshcore_source_links',
        'sourceid IN (SELECT id FROM {local_rayeshcore_source_revs} WHERE courseid = ?)', [$course->id]);
    $DB->delete_records('local_rayeshcore_source_revs', ['courseid' => $course->id]);
    delete_course($course, false);
    delete_user($student);
    delete_user($teacher);
}
