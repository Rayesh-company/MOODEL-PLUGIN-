<?php
// This helper creates synthetic records only on the dedicated deployment qualification databases.
if (PHP_SAPI !== 'cli' || $argc !== 3) {
    exit(1);
}
define('CLI_SCRIPT', true);
require $argv[1];
if (parse_url($CFG->wwwroot, PHP_URL_HOST) !== '127.0.0.1' || !$CFG->noemailever
        || !in_array($CFG->prefix, ['mpqup_', 'mpqnew_'], true)) {
    exit(2);
}
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/user/lib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->libdir . '/questionlib.php');

const FIXTURE_COURSE = 'deployment-qualification-a';
const FIXTURE_QUIZ = 'Deployment qualification legacy Quiz';
const FIXTURE_SESSION = 'Deployment qualification legacy generation';

/** Create the Moodle fixture accounts with the same test-only passwords as the HTTP checks. */
function qualification_user(string $name): int {
    global $CFG, $DB;
    $existing = $DB->get_field('user', 'id', ['username' => $name, 'mnethostid' => $CFG->mnet_localhost_id]);
    if ($existing) {
        return (int) $existing;
    }
    $password = getenv('MOODLE_FIXTURE_USER_PASSWORD');
    if ($password === false || $password === '') {
        throw new RuntimeException('Set MOODLE_FIXTURE_USER_PASSWORD before seeding the qualification fixture.');
    }
    return user_create_user((object) [
        'username' => $name, 'password' => $password, 'firstname' => $name, 'lastname' => 'Fixture',
        'email' => $name . '@fixture.invalid', 'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id,
    ]);
}

/** Store a real historical attempt using native question and quiz APIs. */
function qualification_quiz(\stdClass $course, int $studentid): array {
    global $DB;
    $existing = $DB->get_record('quiz', ['course' => $course->id, 'name' => FIXTURE_QUIZ]);
    if ($existing) {
        $attempt = $DB->get_record('quiz_attempts', ['quiz' => $existing->id, 'userid' => $studentid, 'attempt' => 1], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('quiz', $existing->id, $course->id, false, MUST_EXIST);
        $question = qualification_finish($attempt);
        return [['quizid' => (int) $existing->id, 'cmid' => (int) $cm->id], $question];
    }
    $bank = add_moduleinfo((object) [
        'modulename' => 'qbank', 'module' => $DB->get_field('modules', 'id', ['name' => 'qbank'], MUST_EXIST),
        'course' => $course->id, 'section' => 0, 'visible' => 1, 'visibleoncoursepage' => 1,
        'name' => 'Deployment qualification Question Bank', 'intro' => '', 'introformat' => FORMAT_HTML,
    ], $course);
    $bankcontext = context_module::instance($bank->coursemodule);
    $category = question_get_default_category($bankcontext->id, true);
    $form = (object) [
        'category' => "$category->id,$bankcontext->id", 'qtype' => 'shortanswer', 'name' => 'Fixture triangle',
        'questiontext' => ['text' => 'Name the polygon with three sides.', 'format' => FORMAT_HTML],
        'generalfeedback' => ['text' => '', 'format' => FORMAT_HTML], 'defaultmark' => 1, 'penalty' => 0,
        'usecase' => 0, 'answer' => ['Triangle'], 'fraction' => [1], 'feedback' => [['text' => '', 'format' => FORMAT_HTML]],
        'status' => \core_question\local\bank\question_version_status::QUESTION_STATUS_READY,
    ];
    $question = question_bank::get_qtype('shortanswer')->save_question((object) ['qtype' => 'shortanswer'], $form);
    $quiz = \local_aiquizgen\quiz_builder::create_quiz_with_questions($course->id, FIXTURE_QUIZ, [(int) $question->id], [
        'section' => 0, 'timelimit' => 12, 'attempts' => 2,
    ]);
    $attempt = quiz_prepare_and_start_new_attempt(\mod_quiz\quiz_settings::create($quiz['quizid']), 1, false, false, [], [], $studentid);
    qualification_finish($attempt);
    return [$quiz, $question];
}

/** Use the native submission API with the fields the short-answer form sends. */
function qualification_finish(\stdClass $attempt): object {
    $attemptobj = \mod_quiz\quiz_attempt::create($attempt->id);
    $questionattempt = $attemptobj->get_question_attempt(1);
    if ($attempt->state === \mod_quiz\quiz_attempt::IN_PROGRESS) {
        $_POST = [
            'slots' => '1',
            $questionattempt->get_qt_field_name('answer') => 'Triangle',
            $questionattempt->get_control_field_name('sequencecheck') => (string) $questionattempt->get_sequence_check_count(),
        ];
        $attemptobj->process_submit(time(), true);
        $_POST = [];
    }
    if ($attempt->state !== \mod_quiz\quiz_attempt::FINISHED) {
        $attemptobj->process_grade_submission(time());
    }
    return $questionattempt->get_question();
}

if ($argv[2] === 'seed') {
    global $DB;
    \core\session\manager::set_user(get_admin());
    $a = $DB->get_record('course', ['idnumber' => FIXTURE_COURSE])
        ?: create_course((object) ['category' => 1, 'fullname' => 'Deployment Course A', 'shortname' => 'Deployment A', 'idnumber' => FIXTURE_COURSE]);
    $b = $DB->get_record('course', ['shortname' => 'Deployment B'])
        ?: create_course((object) ['category' => 1, 'fullname' => 'Deployment Course B', 'shortname' => 'Deployment B']);
    $ids = [];
    $plugin = enrol_get_plugin('manual');
    foreach (['teacher.a' => [$a, 'editingteacher'], 'teacher.a2' => [$a, 'teacher'],
            'student.a' => [$a, 'student'], 'teacher.b' => [$b, 'editingteacher']] as $name => [$course, $role]) {
        $ids[$name] = qualification_user($name);
        $manual = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
        $roleid = $DB->get_field('role', 'id', ['shortname' => $role], MUST_EXIST);
        $plugin->enrol_user($manual, $ids[$name], $roleid);
    }
    if ($CFG->prefix === 'mpqup_') {
        [$quiz, $question] = qualification_quiz($a, $ids['student.a']);
        $now = time();
        if (!$DB->record_exists('local_aiquizgen_sessions', ['courseid' => $a->id, 'prompt' => FIXTURE_SESSION])) {
            $transaction = $DB->start_delegated_transaction();
            $session = $DB->insert_record('local_aiquizgen_sessions', (object) [
                'courseid' => $a->id, 'userid' => $ids['teacher.a'], 'prompt' => FIXTURE_SESSION, 'difficulty' => 'standard',
                'qtypes' => 'shortanswer', 'targetqcount' => 1, 'status' => 'published', 'quizid' => $quiz['quizid'],
                'timecreated' => $now, 'timemodified' => $now,
            ]);
            $DB->insert_record('local_aiquizgen_questions', (object) [
                'sessionid' => $session, 'qtype' => 'shortanswer', 'questiontext' => 'Name the polygon with three sides.',
                'questiondata' => json_encode(['acceptedanswers' => ['Triangle']], JSON_THROW_ON_ERROR),
                'moodlequestionid' => $question->id, 'timecreated' => $now, 'timemodified' => $now,
            ]);
            $transaction->allow_commit();
        }
        $role = $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        assign_capability('local/aiquizgen:view', CAP_PROHIBIT, $role, context_course::instance($a->id)->id, true);
        set_config('moodlepluscourseid', (string) $a->id, 'local_aiquizgen');
        set_config('maxquestions', '17', 'local_aiquizgen');
    }
    echo json_encode(['courseA' => (int) $a->id, 'courseB' => (int) $b->id], JSON_THROW_ON_ERROR) . PHP_EOL;
    exit;
}

if ($argv[2] !== 'snapshot' || $CFG->prefix !== 'mpqup_') {
    exit(3);
}
$course = $DB->get_record('course', ['idnumber' => FIXTURE_COURSE], '*', MUST_EXIST);
$session = $DB->get_record('local_aiquizgen_sessions', ['courseid' => $course->id, 'prompt' => FIXTURE_SESSION], '*', MUST_EXIST);
$generated = $DB->get_record('local_aiquizgen_questions', ['sessionid' => $session->id], '*', MUST_EXIST);
$quiz = $DB->get_record('quiz', ['id' => $session->quizid, 'course' => $course->id], '*', MUST_EXIST);
$cm = get_coursemodule_from_instance('quiz', $quiz->id, $course->id, false, MUST_EXIST);
$attempt = $DB->get_record('quiz_attempts', ['quiz' => $quiz->id, 'preview' => 0, 'attempt' => 1], '*', MUST_EXIST);
$grade = $DB->get_record('quiz_grades', ['quiz' => $quiz->id, 'userid' => $attempt->userid], '*', MUST_EXIST);
$role = $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
$override = $DB->get_record('role_capabilities', [
    'roleid' => $role, 'contextid' => context_course::instance($course->id)->id, 'capability' => 'local/aiquizgen:view',
], '*', MUST_EXIST);
if ($attempt->state !== \mod_quiz\quiz_attempt::FINISHED || (float) $grade->grade <= 0) {
    exit(4);
}
echo json_encode([
    'version' => (int) get_config('local_aiquizgen', 'version'),
    'records' => [
        'course' => (int) $course->id, 'session' => $session, 'generated' => $generated, 'quiz' => $quiz,
        'cmid' => (int) $cm->id, 'link' => (new moodle_url('/mod/quiz/view.php', ['id' => $cm->id]))->out(false),
        'question' => $DB->get_record('question', ['id' => $generated->moodlequestionid], '*', MUST_EXIST),
        'attempt' => $attempt, 'grade' => $grade, 'override' => $override,
        'courseSetting' => get_config('local_aiquizgen', 'moodlepluscourseid'), 'limit' => get_config('local_aiquizgen', 'maxquestions'),
    ],
], JSON_THROW_ON_ERROR) . PHP_EOL;
