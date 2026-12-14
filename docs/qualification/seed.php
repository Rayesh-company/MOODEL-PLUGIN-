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

[$options, $unknown] = cli_get_params(['native' => false, 'shortanswer' => false, 'qtype' => null]);
if ($unknown) {
    cli_error('Unknown options: ' . implode(', ', $unknown));
}
$qtypename = $options['qtype'] ?? ($options['shortanswer'] ? 'shortanswer' : 'truefalse');
if (($options['native'] && $qtypename !== 'truefalse') || ($options['shortanswer'] && $qtypename !== 'shortanswer')
        || !in_array($qtypename, ['truefalse', 'shortanswer', 'multichoice', 'match', 'ordering', 'essay'], true)
        || !question_bank::is_qtype_installed($qtypename)) {
    cli_error('Select an installed legacy fixture question type. Use --native for the default comparison fixture.');
}
$mode = $options['native'] ? 'native' : 'legacy';
$suffix = $qtypename === 'truefalse' ? '' : '-' . $qtypename;
$shortname = 'RAYESH-QUALIFICATION-' . strtoupper($mode . $suffix);
if ($DB->record_exists('course', ['shortname' => $shortname])) {
    cli_error('The fixture course already exists. Use a fresh qualification database to seed it again.');
}

$generator = \core\test\testing_util::get_data_generator();
$quizgenerator = $generator->get_plugin_generator('mod_quiz');
\core\session\manager::set_user(get_admin());
$course = $generator->create_course(['shortname' => $shortname, 'format' => 'topics', 'numsections' => 2]);
$teacher = $generator->create_user(['username' => 'qualification-' . $mode . $suffix . '-teacher']);
$student = $generator->create_user(['username' => 'qualification-' . $mode . $suffix . '-student']);
$generator->enrol_user($teacher->id, $course->id, 'editingteacher');
$generator->enrol_user($student->id, $course->id, 'student');

\core\session\manager::set_user($teacher);
$name = match ($qtypename) {
    'truefalse' => 'Synthetic true or false',
    'shortanswer' => 'Synthetic short answer',
    default => 'Synthetic ' . $qtypename,
};
$text = match ($qtypename) {
    'shortanswer', 'multichoice' => 'What is the capital of Iran?',
    'match' => 'Match three countries with their capitals.',
    'ordering' => 'Arrange the numbers in ascending order.',
    'essay' => 'Explain how you can compare two integers.',
    default => 'Two plus two equals four.',
};
$qtype = \question_bank::get_qtype($qtypename);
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
        'qtype' => $qtypename,
        'questiontext' => $text,
    ];
    $questiondata += match ($qtypename) {
        'shortanswer' => ['acceptedanswers' => ['Tehran']],
        'multichoice' => ['answers' => [
            ['text' => 'Tehran', 'iscorrect' => true, 'feedback' => 'Correct capital.'],
            ['text' => 'Shiraz', 'iscorrect' => false, 'feedback' => 'Consider the national capital.'],
        ]],
        'match' => ['pairs' => [
            ['question' => 'Iran', 'answer' => 'Tehran'],
            ['question' => 'France', 'answer' => 'Paris'],
            ['question' => 'Japan', 'answer' => 'Tokyo'],
        ]],
        'ordering' => ['items' => ['One', 'Two', 'Three']],
        'essay' => ['rubric' => 'Credit a valid comparison and a worked example.'],
        default => ['correctanswer' => true],
    };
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
        'qtypes' => $qtypename,
        'targetqcount' => 1,
        'status' => 'published',
        'quizid' => $published['quizid'],
        'timecreated' => $now,
        'timemodified' => $now,
    ]);
    $DB->insert_record('local_aiquizgen_questions', [
        'sessionid' => $sessionid,
        'qtype' => $qtypename,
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
$nexttext = match ($qtypename) {
    'shortanswer', 'multichoice' => 'What is the capital of France?',
    'match' => 'Match three European countries with their capitals.',
    'ordering' => 'Arrange the numbers in descending order.',
    'essay' => 'Explain how you can compare two negative integers.',
    default => 'Two plus two equals five.',
};
$next = [
    'category' => (string) $entry->questioncategoryid,
    'name' => "$name, second version",
    'questiontext' => ['text' => $nexttext, 'format' => FORMAT_HTML],
];
$combinedfeedback = [
    'correctfeedback' => ['text' => 'Second version correct.', 'format' => FORMAT_HTML],
    'partiallycorrectfeedback' => $emptyfeedback, 'incorrectfeedback' => $emptyfeedback,
    'shownumcorrect' => 0,
];
$next += match ($qtypename) {
    'shortanswer' => ['answer' => ['Paris'], 'fraction' => [1.0], 'feedback' => [$emptyfeedback], 'usecase' => 1],
    'multichoice' => [
        'single' => 1, 'shuffleanswers' => 0, 'answernumbering' => '123', 'showstandardinstruction' => 0,
        'answer' => [['text' => 'Paris', 'format' => FORMAT_HTML], ['text' => 'Nice', 'format' => FORMAT_HTML]],
        'fraction' => [1.0, 0.0], 'feedback' => [$emptyfeedback, $emptyfeedback],
    ] + $combinedfeedback,
    'match' => [
        'shuffleanswers' => 0,
        'subquestions' => array_map(static fn(string $country): array => ['text' => $country, 'format' => FORMAT_HTML],
            ['France', 'Italy', 'Spain']),
        'subanswers' => ['Paris', 'Rome', 'Madrid'],
    ] + $combinedfeedback,
    'ordering' => [
        'layouttype' => 1, 'selecttype' => 0, 'selectcount' => 0, 'gradingtype' => 0, 'showgrading' => 1,
        'numberingstyle' => '123',
        'answer' => array_map(static fn(string $item): array => ['text' => $item, 'format' => FORMAT_HTML],
            ['Three', 'Two', 'One']),
    ] + $combinedfeedback,
    'essay' => [
        'responseformat' => 'editor', 'responserequired' => 1, 'responsefieldlines' => 10, 'attachments' => 0,
        'attachmentsrequired' => 0, 'responsetemplate' => $emptyfeedback,
        'graderinfo' => ['text' => 'Check placement on a number line.', 'format' => FORMAT_HTML],
    ],
    default => ['correctanswer' => 0, 'feedbacktrue' => $emptyfeedback, 'feedbackfalse' => $emptyfeedback],
};
$nextquestion = $qtype->save_question($question, (object) $next);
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
$submission = [
    $questionattempt->get_control_field_name('sequencecheck') => (string) $questionattempt->get_sequence_check_count(),
];
$answer = match ($qtypename) {
    'shortanswer' => ['answer' => 'tehran'],
    'essay' => ['answer' => 'Two is less than three.', 'answerformat' => FORMAT_PLAIN],
    'truefalse' => ['answer' => '1'],
    default => $questionattempt->get_question()->get_correct_response(),
};
foreach ($answer as $field => $value) {
    $submission[$questionattempt->get_qt_field_name($field)] = (string) $value;
}
$attemptobject->process_submitted_actions(time(), false, $submission);
$attemptobject->process_submit(time(), false);
$attemptobject->process_grade_submission(time());
$expectedgrade = 10.0;
if ($qtypename === 'essay') {
    \core\session\manager::set_user($teacher);
    require_capability('mod/quiz:grade', $quizcontext);
    $attemptobject = \mod_quiz\quiz_attempt::create($attempt->id);
    if ($attemptobject->get_question_state(1) !== question_state::$needsgrading) {
        cli_error('The essay fixture must await a manual mark.');
    }
    $questionattempt = $attemptobject->get_question_attempt(1);
    $attemptobject->process_submitted_actions(time(), false, [
        'slots' => '1',
        $questionattempt->get_control_field_name('sequencecheck') => (string) $questionattempt->get_sequence_check_count(),
        $questionattempt->get_behaviour_field_name('comment') => 'Give a second example.',
        $questionattempt->get_behaviour_field_name('comment:itemid') => (string) file_get_unused_draft_itemid(),
        $questionattempt->get_behaviour_field_name('commentformat') => (string) FORMAT_PLAIN,
        $questionattempt->get_behaviour_field_name('mark') => '0.8',
        $questionattempt->get_behaviour_field_name('maxmark') => '1',
    ]);
    $expectedgrade = 8.0;
}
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
    || (float) $nativegrade !== $expectedgrade || (float) $gradebook !== $expectedgrade || !in_array('overview', $reports, true)) {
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
