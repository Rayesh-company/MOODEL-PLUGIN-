<?php
// This helper operates only on the disposable local Moodle fixture.
if (PHP_SAPI !== 'cli' || $argc < 3 || $argc > 4) {
    exit(1);
}
define('CLI_SCRIPT', true);
require $argv[1];
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->dirroot . '/group/lib.php');
if (parse_url($CFG->wwwroot, PHP_URL_HOST) !== '127.0.0.1' || !$CFG->noemailever) {
    exit(2);
}
$course = $DB->get_record('course', ['idnumber' => 'plus-a'], '*', MUST_EXIST);
if ($argv[2] === 'seed') {
    $cm = $DB->get_field('course_modules', 'id', ['course' => $course->id, 'idnumber' => 'mplus-quiz-fixture-bank']);
    if (!$cm) {
        $cm = add_moduleinfo((object) [
            'modulename' => 'qbank', 'module' => $DB->get_field('modules', 'id', ['name' => 'qbank'], MUST_EXIST),
            'course' => $course->id, 'section' => 0, 'visible' => 1, 'visibleoncoursepage' => 1,
            'name' => 'Quiz fixture Question Bank', 'intro' => '', 'introformat' => FORMAT_HTML, 'cmidnumber' => 'mplus-quiz-fixture-bank',
        ], $course)->coursemodule;
    }
    $bank = question_get_default_category(context_module::instance($cm)->id, true);
    $group = $DB->get_field('groups', 'id', ['courseid' => $course->id, 'name' => 'Quiz fixture group']);
    if (!$group) {
        $group = groups_create_group((object) ['courseid' => $course->id, 'name' => 'Quiz fixture group']);
    }
    groups_add_member($group, $DB->get_field('user', 'id', ['username' => 'student.a'], MUST_EXIST));
    echo json_encode(['category' => (int) $bank->id, 'group' => (int) $group]);
    exit;
}
if ($argv[2] !== 'inspect' || !isset($argv[3])) {
    exit(3);
}
$cm = get_coursemodule_from_id('quiz', (int) $argv[3], $course->id, false, MUST_EXIST);
$quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
$rows = $DB->get_records_sql("SELECT qs.id, qr.version, q.qtype, qbe.questioncategoryid
                               FROM {quiz_slots} qs
                               JOIN {question_references} qr ON qr.itemid = qs.id AND qr.component = 'mod_quiz'
                               JOIN {question_bank_entries} qbe ON qbe.id = qr.questionbankentryid
                               JOIN {question_versions} qv ON qv.questionbankentryid = qbe.id AND qv.version = qr.version
                               JOIN {question} q ON q.id = qv.questionid
                              WHERE qs.quizid = ? ORDER BY qs.slot", [$quiz->id]);
echo json_encode(['visible' => (int) $cm->visible, 'availability' => json_decode($cm->availability ?? 'null', true),
    'minutes' => (int) ($quiz->timelimit / 60), 'attempts' => (int) $quiz->attempts, 'grade' => (float) $quiz->grade,
    'feedback' => (int) $quiz->reviewrightanswer, 'slots' => array_values($rows)]);
