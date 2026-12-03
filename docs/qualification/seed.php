<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('CLI_SCRIPT', true);
require __DIR__ . '/../../../../config.php';
require_once($CFG->libdir . '/clilib.php');

if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
    || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    cli_error('Run this fixture only in the isolated Rayesh qualification instance.');
}

require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->dirroot . '/mod/quiz/report/reportlib.php');

[$options, $unknown] = cli_get_params(['native' => false]);
if ($unknown) {
    cli_error('Unknown options: ' . implode(', ', $unknown));
}
$mode = $options['native'] ? 'native' : 'legacy';
$shortname = 'RAYESH-QUALIFICATION-' . strtoupper($mode);
if ($DB->record_exists('course', ['shortname' => $shortname])) {
    cli_error('The fixture course already exists. Use a fresh qualification database to seed it again.');
}

$generator = \core\test\testing_util::get_data_generator();
$quizgenerator = $generator->get_plugin_generator('mod_quiz');
\core\session\manager::set_user(get_admin());
$course = $generator->create_course(['shortname' => $shortname, 'format' => 'topics', 'numsections' => 2]);
$teacher = $generator->create_user(['username' => 'qualification-' . $mode . '-teacher']);
$student = $generator->create_user(['username' => 'qualification-' . $mode . '-student']);
$generator->enrol_user($teacher->id, $course->id, 'editingteacher');
$generator->enrol_user($student->id, $course->id, 'student');

\core\session\manager::set_user($teacher);
$name = 'Synthetic true or false';
$text = 'Two plus two equals four.';
$qtype = \question_bank::get_qtype('truefalse');
$emptyfeedback = ['text' => '', 'format' => FORMAT_HTML];
if ($options['native']) {
    $bank = \core_question\local\bank\question_bank_helper::create_default_open_instance($course, 'Synthetic bank');
    $bankcontext = \context_module::instance($bank->id);
    $category = question_get_default_category($bankcontext->id, true);
    $question = $qtype->save_question((object) ['qtype' => 'truefalse'], (object) [
        'category' => (string) $category->id,
        'name' => $name,
        'questiontext' => ['text' => $text, 'format' => FORMAT_HTML],
        'defaultmark' => 1,
        'correctanswer' => 1,
        'feedbacktrue' => $emptyfeedback,
        'feedbackfalse' => $emptyfeedback,
    ]);
    $published = \local_aiquizgen\quiz_builder::create_quiz_with_questions($course->id, 'Synthetic assessment', [$question->id]);
} else {
    // Reproduce pre-cutover data via the legacy builder inside this isolated CLI fixture.
    $questiondata = [
        'name' => $name,
        'qtype' => 'truefalse',
        'questiontext' => $text,
        'correctanswer' => true,
    ];
    $category = \local_aiquizgen\quiz_builder::get_or_create_category($course->id, 'Synthetic question category');
    $questionid = \local_aiquizgen\quiz_builder::create_question($course->id, $category, $questiondata);
    $published = \local_aiquizgen\quiz_builder::create_quiz_with_questions(
        $course->id,
        'Synthetic assessment',
        [$questionid],
        ['timelimit' => 30, 'attempts' => 1, 'preferredbehaviour' => 'deferredfeedback'],
    );
    $now = time();
    $sessionid = $DB->insert_record('local_aiquizgen_sessions', [
        'courseid' => $course->id,
        'userid' => $teacher->id,
        'prompt' => '',
        'difficulty' => 'standard',
        'qtypes' => 'truefalse',
        'targetqcount' => 1,
        'status' => 'published',
        'quizid' => $published['quizid'],
        'timecreated' => $now,
        'timemodified' => $now,
    ]);
    $DB->insert_record('local_aiquizgen_questions', [
        'sessionid' => $sessionid,
        'qtype' => 'truefalse',
        'questiontext' => $text,
        'questiondata' => json_encode($questiondata, JSON_THROW_ON_ERROR),
        'editedbyuser' => 0,
        'repromptcount' => 0,
        'moodlequestionid' => $questionid,
        'timecreated' => $now,
        'timemodified' => $now,
    ]);
}

$quizid = $published['quizid'];
$cmid = $published['cmid'];
$quizcontext = \context_module::instance($cmid);
$slot = $DB->get_record('quiz_slots', ['quizid' => $quizid], '*', MUST_EXIST);
$reference = $DB->get_record('question_references', [
    'usingcontextid' => $quizcontext->id,
    'component' => 'mod_quiz',
    'questionarea' => 'slot',
    'itemid' => $slot->id,
], '*', MUST_EXIST);
$version = $DB->get_record('question_versions', ['questionbankentryid' => $reference->questionbankentryid], '*', MUST_EXIST);
$entry = $DB->get_record('question_bank_entries', ['id' => $reference->questionbankentryid], '*', MUST_EXIST);
$question = $DB->get_record('question', ['id' => $version->questionid], '*', MUST_EXIST);
$quiz = \mod_quiz\quiz_settings::create($quizid);
$quiz->get_structure()->update_slot_version($slot->id, (int) $version->version);
$nextquestion = $qtype->save_question($question, (object) [
    'category' => (string) $entry->questioncategoryid,
    'name' => 'Synthetic true or false, second version',
    'questiontext' => ['text' => 'Two plus two equals five.', 'format' => FORMAT_HTML],
    'correctanswer' => 0,
    'feedbacktrue' => $emptyfeedback,
    'feedbackfalse' => $emptyfeedback,
]);
$nextversion = $DB->get_record('question_versions', ['questionid' => $nextquestion->id], '*', MUST_EXIST);

set_coursemodule_visible($cmid, 0);
if (get_fast_modinfo($course->id, $student->id)->get_cm($cmid)->uservisible) {
    cli_error('The hidden quiz is visible to an enrolled student.');
}
set_coursemodule_visible($cmid, 1);
\core\session\manager::set_user($student);
$cm = get_fast_modinfo($course->id, $student->id)->get_cm($cmid);
if (!$cm->uservisible || !has_capability('mod/quiz:attempt', $quizcontext, $student)) {
    cli_error('The enrolled student cannot access the synthetic quiz.');
}
$attempt = $quizgenerator->create_attempt($quizid, $student->id);
$attemptobject = \mod_quiz\quiz_attempt::create($attempt->id);
$questionattempt = $attemptobject->get_question_attempt(1);
$attemptobject->process_submitted_actions(time(), false, [
    $questionattempt->get_control_field_name('sequencecheck') => (string) $questionattempt->get_sequence_check_count(),
    $questionattempt->get_qt_field_name('answer') => '1',
]);
$attemptobject->process_submit(time(), false);
$attemptobject->process_grade_submission(time());
$finished = $DB->get_record('quiz_attempts', ['id' => $attempt->id], '*', MUST_EXIST);
$actualquestion = $DB->get_field('question_attempts', 'questionid', ['questionusageid' => $finished->uniqueid], MUST_EXIST);
$nativegrade = $DB->get_field('quiz_grades', 'grade', ['quiz' => $quizid, 'userid' => $student->id], MUST_EXIST);
$gradeitem = $DB->get_record('grade_items', [
    'courseid' => $course->id,
    'itemtype' => 'mod',
    'itemmodule' => 'quiz',
    'iteminstance' => $quizid,
], '*', MUST_EXIST);
$gradebook = $DB->get_field('grade_grades', 'finalgrade', ['itemid' => $gradeitem->id, 'userid' => $student->id], MUST_EXIST);

\core\session\manager::set_user($teacher);
$reports = quiz_report_list($quizcontext);
if ($finished->state !== 'finished' || (int) $actualquestion !== (int) $version->questionid
    || (int) $nextversion->questionbankentryid !== (int) $entry->id
    || (int) $nextversion->version !== (int) $version->version + 1
    || (float) $nativegrade !== 10.0 || (float) $gradebook !== 10.0 || !in_array('overview', $reports, true)) {
    cli_error('Fixture did not preserve the pinned question or produce the expected native attempt, grades and report access.');
}

echo json_encode([
    'mode' => $mode,
    'courseid' => (int) $course->id,
    'quizid' => $quizid,
    'cmid' => $cmid,
    'version' => (int) $version->version,
    'later_version' => (int) $nextversion->version,
    'hidden_from_student' => true,
    'attempt' => $finished->state,
    'quiz_grade' => (float) $nativegrade,
    'gradebook_grade' => (float) $gradebook,
    'teacher_reports' => array_values($reports),
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
