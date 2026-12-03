<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_aiquizgen\quiz_builder;
use local_aiquizgen\quiz_publication;
use local_rayeshcore\artifact_registry;
use local_rayeshcore\release_authorization;
use local_rayeshcore\source_registry;
use mod_quiz\question\display_options;
use mod_quiz\quiz_attempt;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/gradelib.php');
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
$course = $generator->create_course([
    'shortname' => 'rayesh-graded-' . $suffix,
    'groupmode' => SEPARATEGROUPS,
    'groupmodeforce' => 1,
]);
$teacher = $generator->create_user(['username' => 'rayesh-grader-' . $suffix]);
$student = $generator->create_user(['username' => 'rayesh-graded-student-' . $suffix]);
$other = $generator->create_user(['username' => 'rayesh-graded-other-' . $suffix]);
$source = $package = $artifact = $revision = $approval = null;

try {
    $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
    $generator->enrol_user($student->id, $course->id, 'student');
    $generator->enrol_user($other->id, $course->id, 'student');
    $group = $generator->create_group(['courseid' => $course->id]);
    $othergroup = $generator->create_group(['courseid' => $course->id]);
    $generator->create_group_member(['groupid' => $group->id, 'userid' => $student->id]);
    $generator->create_group_member(['groupid' => $othergroup->id, 'userid' => $other->id]);

    $resource = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => 'graded-fixture.txt']);
    $filecontext = context_module::instance($resource->cmid);
    $file = get_file_storage()->get_file($filecontext->id, 'mod_resource', 'content', 0, '/', 'graded-fixture.txt');
    $bank = \core_question\local\bank\question_bank_helper::create_default_open_instance($course, 'Graded question bank');
    $category = question_get_default_category(context_module::instance($bank->id)->id, true);
    $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 1], '*', MUST_EXIST);

    \core\session\manager::set_user($teacher);
    $source = source_registry::register($course->id, $resource->cmid, $file->get_id());
    $package = artifact_registry::create_package($course->id, 'Graded assessment package');
    $artifact = artifact_registry::create_artifact($course->id, $package->id, 'quiz', 'Graded assessment draft');
    $rubric = 'Award credit for stating the relationship and giving an example.';
    $evidence = ['sourceRevisionId' => (int) $source->id, 'quote' => $file->get_content()];
    $revision = artifact_registry::add_revision($course->id, $artifact->id, [
        'kind' => 'quiz_draft', 'sourceRevisionId' => (int) $source->id,
        'questions' => [
            [
                'qtype' => 'truefalse', 'name' => 'Graded comparison', 'questiontext' => 'Is x < y equivalent to y > x?',
                'generalfeedback' => 'Review the comparison.', 'mark' => 2.5, 'defaultmark' => 2.5, 'correctanswer' => true,
                'feedbacktrue' => 'Correct.', 'feedbackfalse' => 'Compare the order of the operands.', 'evidence' => $evidence,
            ],
            [
                'qtype' => 'essay', 'name' => 'Graded explanation', 'questiontext' => 'Explain the comparison with an example.',
                'generalfeedback' => 'Review your example.', 'mark' => 7.5, 'defaultmark' => 7.5,
                'rubric' => $rubric, 'evidence' => $evidence,
            ],
        ],
    ], [(int) $source->id]);
    $approval = release_authorization::approve($course->id, $revision->id, $revision->contenthash);
    $now = time();
    $settings = [
        'title' => 'Approved graded assessment', 'sectionid' => (int) $section->id, 'bankcmid' => (int) $bank->id,
        'purpose' => 'graded', 'groupid' => (int) $group->id, 'timeopen' => $now - HOURSECS, 'timeclose' => $now + HOURSECS,
        'timelimit' => 600, 'attempts' => 2, 'grade' => 20, 'feedback' => 'after_close',
    ];
    $expectfailure(static fn() => release_authorization::authorize(
        $course->id, $revision->id, array_replace($settings, ['timeclose' => 0]),
    ), 'releaseinvalid');
    $expectfailure(static fn() => quiz_builder::create_question(
        $course->id, $category, ['qtype' => 'description'], plaintext: true,
    ), 'quizpublicationunsupportedtype');
    $tooprecise = json_decode($revision->payloadjson, true, flags: JSON_THROW_ON_ERROR)['questions'][0];
    $tooprecise['defaultmark'] = $tooprecise['mark'] = 0.000001;
    $expectfailure(static fn() => quiz_builder::create_question(
        $course->id, $category, $tooprecise, plaintext: true,
    ), 'quizpublicationinvalidmark');
    $authorization = release_authorization::authorize($course->id, $revision->id, $settings);
    $receipt = quiz_publication::publish($course->id, $authorization->id);
    if ($receipt->status !== 'published' || (int) $receipt->approvalid !== (int) $approval->id) {
        throw new RuntimeException('The exact approved graded quiz was not published.');
    }

    $quiz = $DB->get_record('quiz', ['id' => $receipt->nativeinstanceid], '*', MUST_EXIST);
    $module = get_coursemodule_from_id('quiz', $receipt->nativecmid, $course->id, false, MUST_EXIST);
    $quizcontext = context_module::instance($module->id);
    $afterattempt = display_options::make_from_quiz($quiz, display_options::IMMEDIATELY_AFTER);
    $whileopen = display_options::make_from_quiz($quiz, display_options::LATER_WHILE_OPEN);
    $afterclose = display_options::make_from_quiz($quiz, display_options::AFTER_CLOSE);
    if ((int) $module->section !== (int) $section->id || !$module->visible || $quiz->name !== $settings['title']
            || (int) groups_get_activity_groupmode($module, $course) !== SEPARATEGROUPS
            || (int) $quiz->timeopen !== $settings['timeopen'] || (int) $quiz->timeclose !== $settings['timeclose']
            || (int) $quiz->timelimit !== 600 || (int) $quiz->attempts !== 2 || (float) $quiz->grade !== 20.0
            || (float) $quiz->sumgrades !== 10.0 || $afterattempt->rightanswer || $whileopen->rightanswer
            || $afterattempt->generalfeedback || $whileopen->generalfeedback || !$afterclose->rightanswer
            || !$afterclose->generalfeedback || $afterclose->marks !== display_options::MARK_AND_MAX) {
        throw new RuntimeException('Moodle did not compile the approved graded settings or feedback window.');
    }

    $slots = $DB->get_records('quiz_slots', ['quizid' => $quiz->id], 'slot ASC');
    if (count($slots) !== 2 || array_map(static fn(stdClass $slot): float => (float) $slot->maxmark, array_values($slots))
            !== [2.5, 7.5]) {
        throw new RuntimeException('The native Quiz did not retain the approved slot marks.');
    }
    $pinnedquestions = [];
    foreach ($slots as $slot) {
        $reference = $DB->get_record('question_references', [
            'component' => 'mod_quiz', 'questionarea' => 'slot', 'itemid' => $slot->id, 'usingcontextid' => $quizcontext->id,
        ], '*', MUST_EXIST);
        if ((int) $reference->version < 1
                || (int) $DB->get_field('question_bank_entries', 'questioncategoryid', ['id' => $reference->questionbankentryid])
                    !== (int) $category->id) {
            throw new RuntimeException('The quiz slot did not pin the authorized Question Bank version.');
        }
        $pinnedquestions[(int) $slot->slot] = $DB->get_record('question_versions', [
            'questionbankentryid' => $reference->questionbankentryid, 'version' => $reference->version,
        ], '*', MUST_EXIST);
    }

    \core\session\manager::set_user($other);
    if (!has_capability('mod/quiz:attempt', $quizcontext)
            || get_fast_modinfo($course->id, $other->id)->get_cm($module->id)->uservisible) {
        throw new RuntimeException('The activity restriction did not deny an enrolled student in another group.');
    }
    \core\session\manager::set_user($student);
    if (!has_capability('mod/quiz:attempt', $quizcontext)
            || !get_fast_modinfo($course->id, $student->id)->get_cm($module->id)->uservisible) {
        throw new RuntimeException('An enrolled student in the authorized group could not attempt the quiz.');
    }
    $quizgenerator = $generator->get_plugin_generator('mod_quiz');
    $submit = static function (int $attemptid): void {
        $attempt = quiz_attempt::create($attemptid);
        $comparison = $attempt->get_question_attempt(1);
        $essay = $attempt->get_question_attempt(2);
        $now = time();
        $attempt->process_submitted_actions($now, false, [
            'slots' => '1,2',
            $comparison->get_control_field_name('sequencecheck') => (string) $comparison->get_sequence_check_count(),
            $comparison->get_qt_field_name('answer') => '1',
            $essay->get_control_field_name('sequencecheck') => (string) $essay->get_sequence_check_count(),
            $essay->get_qt_field_name('answer') => 'For example, two is less than three.',
            $essay->get_qt_field_name('answerformat') => (string) FORMAT_PLAIN,
        ]);
        $attempt->process_submit($now, false);
        $attempt->process_grade_submission($now);
    };
    $attempt = $quizgenerator->create_attempt($quiz->id, $student->id);
    $submit($attempt->id);

    \core\session\manager::set_user($teacher);
    require_capability('mod/quiz:grade', $quizcontext);
    $attemptobj = quiz_attempt::create($attempt->id);
    $essay = $attemptobj->get_question_attempt(2);
    $gradebook = grade_get_grades($course->id, 'mod', 'quiz', $quiz->id, $student->id);
    $gradeitem = $gradebook->items[0] ?? null;
    if (!$attemptobj->is_finished() || $attemptobj->get_question_state(2) !== question_state::$needsgrading
            || (float) $attemptobj->get_question_attempt(1)->get_mark() !== 2.5
            || $essay->get_question()->graderinfo !== $rubric || $essay->get_question()->graderinfoformat != FORMAT_PLAIN
            || !$gradeitem || (float) $gradeitem->grademax !== 20.0 || $gradeitem->grades[$student->id]->grade !== null) {
        throw new RuntimeException('The native attempt did not await manual essay grading or matched the wrong grade scale.');
    }

    // Use the same Quiz action as the native manual-grading form.
    $comment = 'State the relationship more explicitly.';
    $attemptobj->process_submitted_actions(time(), false, [
        'slots' => '2',
        $essay->get_control_field_name('sequencecheck') => (string) $essay->get_sequence_check_count(),
        $essay->get_behaviour_field_name('comment') => $comment,
        $essay->get_behaviour_field_name('comment:itemid') => (string) file_get_unused_draft_itemid(),
        $essay->get_behaviour_field_name('commentformat') => (string) FORMAT_PLAIN,
        $essay->get_behaviour_field_name('mark') => '6',
        $essay->get_behaviour_field_name('maxmark') => '7.5',
    ]);
    $assertgraded = static function () use ($course, $quiz, $student, $attempt, $comment): void {
        $graded = quiz_attempt::create($attempt->id);
        $essay = $graded->get_question_attempt(2);
        $gradebook = grade_get_grades($course->id, 'mod', 'quiz', $quiz->id, $student->id);
        if ($graded->get_question_state(2)->get_summary_state() !== 'manuallygraded' || (float) $essay->get_mark() !== 6.0
                || $essay->get_manual_comment()[0] !== $comment || (float) $graded->get_sum_marks() !== 8.5
                || (float) quiz_get_best_grade($quiz, $student->id) !== 17.0
                || (float) ($gradebook->items[0]->grades[$student->id]->grade ?? 0) !== 17.0 || $gradebook->errors) {
            throw new RuntimeException('Moodle did not retain the official 17/20 grade from the manually graded attempt.');
        }
    };
    $assertgraded();

    $pinnedessay = $pinnedquestions[2];
    $original = $DB->get_record('question', ['id' => $pinnedessay->questionid], '*', MUST_EXIST);
    $updated = question_bank::get_qtype('essay')->save_question($original, (object) [
        'category' => $category->id . ',' . $category->contextid,
        'name' => $original->name,
        'questiontext' => ['text' => 'Different prompt in the Question Bank.', 'format' => FORMAT_PLAIN],
        'status' => $pinnedessay->status,
        'responseformat' => 'editor', 'responserequired' => 1, 'responsefieldlines' => 15,
        'attachments' => 0, 'attachmentsrequired' => 0,
        'graderinfo' => ['text' => 'Different rubric.', 'format' => FORMAT_PLAIN],
        'responsetemplate' => ['text' => '', 'format' => FORMAT_HTML],
    ]);
    $newversion = $DB->get_record('question_versions', ['questionid' => $updated->id], '*', MUST_EXIST);
    if ((int) $newversion->questionbankentryid !== (int) $pinnedessay->questionbankentryid
            || (int) $newversion->version <= (int) $pinnedessay->version) {
        throw new RuntimeException('The fixture did not create a later version of the same bank question.');
    }
    $repeat = quiz_publication::publish($course->id, $authorization->id);
    if ((int) $repeat->id !== (int) $receipt->id || (int) $repeat->nativecmid !== (int) $receipt->nativecmid
            || $DB->count_records('quiz', ['course' => $course->id]) !== 1) {
        throw new RuntimeException('Retrying publication replaced the graded activity.');
    }

    \core\session\manager::set_user($student);
    $second = $quizgenerator->create_attempt($quiz->id, $student->id);
    $submit($second->id);
    $secondobj = quiz_attempt::create($second->id);
    if ((int) $secondobj->get_attempt_number() !== 2 || !$secondobj->is_finished()
            || (int) $secondobj->get_question_attempt(2)->get_question_id() !== (int) $pinnedessay->questionid
            || $secondobj->get_question_attempt(2)->get_question()->graderinfo !== $rubric
            || $secondobj->get_question_state(2) !== question_state::$needsgrading) {
        throw new RuntimeException('The later attempt did not keep the original approved essay pin.');
    }
    \core\session\manager::set_user($teacher);
    $assertgraded();
    echo "Native graded Quiz publication and manual essay grading fixture passed.\n";
} finally {
    \core\session\manager::set_user($admin);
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
    delete_user($other);
    delete_user($student);
    delete_user($teacher);
}
