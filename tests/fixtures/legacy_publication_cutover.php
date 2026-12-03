<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use local_aiquizgen\external\generate_questions;
use local_aiquizgen\external\publish_quiz;
use local_aiquizgen\external\reprompt_question;
use local_aiquizgen\external\scan_resources;

define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');

if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    throw new RuntimeException('Run this fixture only in the isolated Rayesh qualification instance.');
}

$standalone = ($argv[1] ?? null) === '--standalone';
if ($standalone === (bool) get_config('local_rayeshcore', 'version')) {
    throw new RuntimeException('The fixture requires the requested Core or standalone installation lane.');
}
$CFG->forced_plugin_settings['local_aiquizgen']['ai_engine'] = 'disabled';

$generator = \core\test\testing_util::get_data_generator();
$admin = get_admin();
\core\session\manager::set_user($admin);
$suffix = bin2hex(random_bytes(5));
$course = $generator->create_course(['shortname' => 'rayesh-cutover-' . $suffix]);
$teacher = $generator->create_user(['username' => 'rayesh-cutover-teacher-' . $suffix]);
$student = $generator->create_user(['username' => 'rayesh-cutover-student-' . $suffix]);

try {
    $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
    $generator->enrol_user($student->id, $course->id, 'student');
    $resource = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => 'notes.txt']);
    $file = get_file_storage()->get_file(
        context_module::instance($resource->cmid)->id,
        'mod_resource',
        'content',
        0,
        '/',
        'notes.txt',
    );
    \core\session\manager::set_user($teacher);
    $context = context_course::instance($course->id);
    $publish = static fn(string $questions): array => publish_quiz::execute(
        $course->id,
        'Synthetic legacy assessment',
        'Synthetic legacy category',
        $questions,
        30,
        1,
        'deferredfeedback',
    );
    $questions = json_encode([[
        'qtype' => 'truefalse',
        'questiontext' => 'Two plus two equals four.',
        'correctanswer' => true,
    ]], JSON_THROW_ON_ERROR);
    $scan = static fn(): array => scan_resources::execute($course->id);
    $generate = static fn(): array => generate_questions::execute(
        $course->id,
        'Use the synthetic notes.',
        [$file->get_id()],
        1,
        'analytical',
        ['truefalse'],
        'en',
    );
    $reprompt = static fn(): array => reprompt_question::execute($course->id, $questions, 'Rephrase the question.');
    $routes = [
        'generate' => $generate,
        'reprompt' => $reprompt,
        'scan' => $scan,
        'publish' => static fn() => $publish($questions),
    ];
    $outcome = static function (callable $route): string {
        try {
            $route();
        } catch (moodle_exception $exception) {
            return $exception->errorcode;
        }
        return 'success';
    };

    \core\session\manager::set_user($student);
    foreach ($routes as $name => $route) {
        if ($outcome($route) !== 'nopermissions') {
            throw new RuntimeException("The $name route must check Moodle capability first.");
        }
    }
    \core\session\manager::set_user($teacher);

    if ($standalone) {
        if (array_map('intval', array_column($scan()['files'], 'id')) !== [(int) $file->get_id()]
                || $outcome($generate) !== 'ai_route_unconfigured' || $outcome($reprompt) !== 'ai_route_unconfigured') {
            throw new RuntimeException('The standalone scan, generation and reprompt routes changed.');
        }
        $published = $publish($questions);
        if (!$published['status'] || $published['questionscount'] !== 1
                || !$DB->record_exists('quiz', ['id' => $published['quizid'], 'course' => $course->id])
                || !$DB->record_exists('local_aiquizgen_sessions', ['quizid' => $published['quizid'], 'status' => 'published'])) {
            throw new RuntimeException('The standalone teacher could not publish the synthetic assessment.');
        }
    } else {
        $routes['publish_empty'] = static fn() => $publish('[]');
        $unexpected = [];
        foreach ($routes as $name => $route) {
            $actual = $outcome($route);
            if ($actual !== 'legacystudiorequired') {
                $unexpected[] = "$name=$actual";
            }
        }
        if ($unexpected) {
            throw new RuntimeException('The Core lane did not gate legacy routes: ' . implode(', ', $unexpected));
        }
        if ($DB->record_exists('quiz', ['course' => $course->id])
                || $DB->record_exists('question_categories', ['contextid' => $context->id])
                || $DB->record_exists('local_aiquizgen_sessions', ['courseid' => $course->id])) {
            throw new RuntimeException('The blocked request changed the quiz, Question Bank or legacy metadata.');
        }
    }
    echo "Legacy publication cutover fixture passed.\n";
} finally {
    \core\session\manager::set_user($admin);
    foreach ($DB->get_records('local_aiquizgen_sessions', ['courseid' => $course->id], '', 'id') as $session) {
        $DB->delete_records('local_aiquizgen_questions', ['sessionid' => $session->id]);
    }
    $DB->delete_records('local_aiquizgen_sessions', ['courseid' => $course->id]);
    delete_course($course, false);
    delete_user($teacher);
    delete_user($student);
}
