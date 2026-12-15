<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_aiquizgen\quiz_builder;
use mod_quiz\quiz_attempt;
use mod_quiz\quiz_settings;
use mod_rayeshassistant\assessment_policy;
use mod_rayeshassistant\answer;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->libdir . '/questionlib.php');

if (!in_array($CFG->wwwroot, ['http://127.0.0.1:8093', 'http://127.0.0.1:8094'], true) || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    throw new RuntimeException('Run this fixture only in the isolated Moodle environment.');
}

$generator = \core\test\testing_util::get_data_generator();
$quizgenerator = $generator->get_plugin_generator('mod_quiz');
$admin = get_admin();
\core\session\manager::set_user($admin);
$suffix = bin2hex(random_bytes(6));
$course = $generator->create_course(['shortname' => 'rayesh-exam-' . $suffix, 'groupmode' => SEPARATEGROUPS]);
$othercourse = $generator->create_course(['shortname' => 'rayesh-exam-other-' . $suffix]);
$teacher = $generator->create_user(['username' => 'rayesh-exam-teacher-' . $suffix]);
$student = $generator->create_user(['username' => 'rayesh-exam-student-' . $suffix]);
$accommodated = $generator->create_user(['username' => 'rayesh-exam-accommodated-' . $suffix]);
$outside = $generator->create_user(['username' => 'rayesh-exam-outside-' . $suffix]);
$users = [$teacher, $student, $accommodated, $outside];
$check = static function (stdClass $user, stdClass $target, bool $expected, string $message): void {
    \core\session\manager::set_user($user);
    \course_modinfo::clear_instance_cache((int) $target->id);
    if (assessment_policy::blocks((int) $target->id) !== $expected) {
        throw new RuntimeException($message);
    }
};

try {
    $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
    foreach ([$student, $accommodated, $outside] as $user) {
        $generator->enrol_user($user->id, $course->id, 'student');
    }
    $generator->enrol_user($student->id, $othercourse->id, 'student');
    $group = $generator->create_group(['courseid' => $course->id]);
    $generator->create_group_member(['groupid' => $group->id, 'userid' => $student->id]);
    $generator->create_group_member(['groupid' => $group->id, 'userid' => $accommodated->id]);
    $availability = json_encode(\core_availability\tree::get_root_json([
        \availability_group\condition::get_json($group->id),
    ]), JSON_THROW_ON_ERROR);
    $bank = \core_question\local\bank\question_bank_helper::create_default_open_instance($course, 'Assessment policy fixture bank');
    $category = question_get_default_category(context_module::instance($bank->id)->id, true);
    $questionid = quiz_builder::create_question($course->id, $category, [
        'name' => 'Fixture comparison', 'qtype' => 'truefalse', 'questiontext' => 'Is 2 + 2 = 4?',
        'mark' => 1.0, 'defaultmark' => 1.0, 'correctanswer' => true,
        'feedbacktrue' => '', 'feedbackfalse' => '', 'generalfeedback' => '',
    ], plaintext: true);
    $makequiz = static function (array $settings) use ($quizgenerator, $course, $questionid): stdClass {
        $quiz = $quizgenerator->create_instance(['course' => $course->id] + $settings);
        quiz_add_quiz_question($questionid, $quiz);
        quiz_settings::create($quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
        return $quiz;
    };

    $now = time();
    $makequiz(['grade' => 0, 'timeopen' => $now - 100, 'timeclose' => $now + 1800]);
    $check($student, $course, false, 'Zero-grade practice unexpectedly blocked learning.');
    \core\session\manager::set_user($teacher);
    $assistantinfo = [
        'course' => $course->id, 'section' => 1, 'modulename' => 'rayeshassistant',
        'module' => $DB->get_field('modules', 'id', ['name' => 'rayeshassistant'], MUST_EXIST),
        'name' => 'Protected assessment fixture assistant', 'visible' => 1, 'visibleoncoursepage' => 1,
    ];
    $assistant = add_moduleinfo((object) $assistantinfo, $course);
    $hints = add_moduleinfo((object) (['mode' => 'hints', 'name' => 'Protected assessment Hints first'] + $assistantinfo), $course);
    $cmid = (int) $assistant->coursemodule;
    $quiz = $makequiz(['name' => 'Accommodation and grace fixture', 'grade' => 10, 'attempts' => 1,
        'availability' => $availability, 'timeopen' => $now + 600, 'timeclose' => $now + 1200,
        'duedate' => $now + 900, 'timelimit' => 3600, 'overduehandling' => 'graceperiod', 'graceperiod' => 600]);
    $changequiz = static function (array $fields) use ($DB, $quiz, $teacher): void {
        \core\session\manager::set_user($teacher);
        $DB->update_record('quiz', (object) (['id' => $quiz->id] + $fields));
    };
    $check($student, $course, false, 'A future Quiz blocked learning before it opened.');
    if (answer::ask($cmid, 'Help me learn about circles.')['status'] !== 'unavailable') {
        throw new RuntimeException('An inactive assessment affected the ordinary assistant path.');
    }
    $changequiz(['timeopen' => $now - 1800, 'timeclose' => $now + 1200, 'duedate' => $now - 100]);
    $check($student, $course, true, 'An available first attempt did not activate protection after its display due date.');
    $changequiz(['subnet' => '192.0.2.0/24', 'password' => 'synthetic quiz entry check']);
    $check($student, $course, true, 'Changing to a browser outside the Quiz IP range lifted assessment protection.');
    $changequiz(['subnet' => '', 'password' => '']);
    \core\session\manager::set_user($student);
    $protected = ['status' => 'protected', 'mode' => 'explain', 'citations' => []];
    if (answer::ask($cmid, 'Help me learn about circles.') !== $protected || answer::release_buffered($cmid, [
            'status' => 'grounded', 'mode' => 'explain', 'citations' => [['text' => 'Fixture citation']],
        ]) !== $protected) {
        throw new RuntimeException('The answer path or buffered release bypassed a newly protected native assessment.');
    }
    if (answer::ask($hints->coursemodule, 'Help me learn about circles.') !== answer::outcome('protected', 'hints')) {
        throw new RuntimeException('Hints first bypassed native graded assessment protection.');
    }
    $check($outside, $course, false, 'A group-restricted quiz blocked a learner outside its audience.');
    $check($student, $othercourse, false, 'Assessment protection leaked across courses.');
    $check($teacher, $course, false, 'A teacher preview triggered a learner assessment restriction.');

    \core\session\manager::set_user($student);
    $attempt = $quizgenerator->create_attempt($quiz->id, $student->id);
    $before = $DB->get_record('quiz_attempts', ['id' => $attempt->id], '*', MUST_EXIST);
    $check($student, $course, true, 'An official active attempt failed to block despite the one-attempt limit.');
    if ($before != $DB->get_record('quiz_attempts', ['id' => $attempt->id], '*', MUST_EXIST)) {
        throw new RuntimeException('The policy mutated an official attempt.');
    }
    \core\session\manager::set_user($student);
    $attemptobject = quiz_attempt::create($attempt->id);
    $attemptobject->process_submit($now, false);
    $attemptobject->process_grade_submission($now);
    $check($student, $course, false, 'A student with a consumed attempt remained protected after submitting.');
    $changequiz(['attempts' => 2, 'delay1' => 600]);
    $check($student, $course, false, 'A native waiting period did not delay reattempt protection.');
    $changequiz(['delay1' => 0]);
    $check($student, $course, true, 'A remaining allowed attempt should activate protection.');

    $changequiz(['timeclose' => $now - 120, 'attempts' => 1]);
    $overrides = quiz_settings::create($quiz->id)->get_override_manager();
    $groupoverrideid = $overrides->save_override(['groupid' => $group->id, 'timeclose' => $now + 900]);
    $check($accommodated, $course, true, 'An eligible group override failed after the base Quiz closed.');
    \core\session\manager::set_user($teacher);
    $overrides->save_override(['userid' => $student->id, 'timeclose' => $now - 180, 'attempts' => 2]);
    $check($student, $course, false, 'An individual close time must take precedence over a later group override.');
    \core\session\manager::set_user($teacher);
    $overrides->save_override(['id' => $groupoverrideid, 'groupid' => $group->id, 'timeclose' => $now - 60]);
    $check($accommodated, $course, false, 'A closed group window did not stop protecting a learner without an individual override.');
    \core\session\manager::set_user($teacher);
    $accommodationid = $overrides->save_override(['userid' => $accommodated->id, 'timeclose' => $now + 1800, 'timelimit' => 7200]);
    $check($accommodated, $course, true, 'An individual accommodation failed to protect after the base quiz closed.');
    $accommodatedattempt = $quizgenerator->create_attempt($quiz->id, $accommodated->id);
    $check($accommodated, $course, true, 'A still-active accommodated attempt failed to block.');

    \core\session\manager::set_user($teacher);
    $overrides->save_override(['id' => $accommodationid, 'userid' => $accommodated->id, 'timeclose' => $now - 180]);
    $DB->set_field('quiz_attempts', 'state', quiz_attempt::OVERDUE, ['id' => $accommodatedattempt->id]);
    $check($accommodated, $course, true, 'Submission-only grace must remain protected for an official overdue attempt.');
    \core\session\manager::set_user($teacher);
    $overrides->save_override(['id' => $accommodationid, 'userid' => $accommodated->id, 'timeclose' => $now - 1200]);
    $check($accommodated, $course, false, 'A stale overdue row extended protection after grace expired.');

    \core\session\manager::set_user($teacher);
    set_coursemodule_visible($quiz->cmid, 0);
    $open = $makequiz(['grade' => 10, 'timeopen' => 0, 'timeclose' => 0, 'attempts' => 0]);
    $check($student, $course, true, 'An open-ended and unlimited graded Quiz failed to protect.');
    \core\session\manager::set_user($teacher);
    set_coursemodule_visible($open->cmid, 0);
    $check($student, $course, false, 'Hidden graded activities unexpectedly blocked learning.');
    echo "Protected assessment fixture verified scoped graded windows, official attempts, overrides and native grace.\n";
} finally {
    \core\session\manager::set_user($admin);
    delete_course($course, false);
    delete_course($othercourse, false);
    foreach ($users as $user) {
        delete_user($user);
    }
}
