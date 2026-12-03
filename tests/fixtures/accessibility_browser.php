<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use local_rayeshcore\artifact_registry;
use local_rayeshcore\course_jobs;
use local_rayeshcore\source_registry;

define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/questionlib.php');

$mode = $argv[1] ?? '';
$run = $argv[2] ?? '';
$language = $argv[3] ?? '';
if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
        || !preg_match('/\A[0-9a-f]{12}\z/', $run) || !in_array($language, ['en', 'fa'], true)) {
    throw new RuntimeException('Run this fixture only in the isolated Rayesh qualification instance.');
}

$shortname = "rayesh-a11y-$run-$language";
$generator = \core\test\testing_util::get_data_generator();
\core\session\manager::set_user(get_admin());

if ($mode === 'seed') {
    $password = getenv('RAYESH_FIXTURE_TEACHER_PASSWORD');
    if (!$password) {
        throw new RuntimeException('The synthetic teacher needs a password supplied through the environment.');
    }
    $course = $generator->create_course(['shortname' => $shortname, 'fullname' => "Rayesh · $shortname", 'format' => 'topics']);
    $teacher = $generator->create_user(['username' => $shortname, 'password' => $password, 'lang' => $language]);
    $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
    $generator->create_module('resource', ['course' => $course->id, 'name' => 'هندسه Geometry', 'defaultfilename' => 'geometry.txt']);
    $notes = $generator->create_module('resource', ['course' => $course->id, 'name' => 'Lecture notes', 'defaultfilename' => 'notes.txt']);
    $bank = \core_question\local\bank\question_bank_helper::create_default_open_instance($course, 'Geometry Question Bank');
    question_get_default_category(context_module::instance($bank->id)->id, true);
    \core\session\manager::set_user($teacher);
    $file = get_file_storage()->get_file(context_module::instance($notes->cmid)->id, 'mod_resource', 'content', 0, '/', 'notes.txt');
    source_registry::register($course->id, $notes->cmid, $file->get_id());
    echo json_encode(['courseId' => (int) $course->id, 'username' => $teacher->username], JSON_THROW_ON_ERROR);
    exit;
}

$course = $DB->get_record('course', ['shortname' => $shortname]);
$teacher = $DB->get_record('user', ['username' => $shortname, 'deleted' => 0]);
if ($mode === 'disabledtype' && $course && $teacher) {
    \core\session\manager::set_user($teacher);
    question_bank::get_config()->essay_disabled = 1;
    $notes = source_registry::list_resources($course->id)[0];
    $source = source_registry::register($course->id, $notes['cmid'], $notes['fileid']);
    $package = artifact_registry::create_package($course->id, 'Disabled native question type check');
    try {
        course_jobs::enqueue($course->id, $source->id, null, $package->id, [
            'title' => 'Disabled native type', 'language' => $language, 'count' => 1, 'types' => ['essay'],
        ]);
    } catch (moodle_exception $exception) {
        if ($exception->errorcode !== 'processingunsupportedtype') {
            throw $exception;
        }
        if (in_array('essay', course_jobs::available_question_types(), true)
                || $DB->record_exists('local_rayeshcore_jobs', ['courseid' => $course->id, 'packageid' => $package->id])) {
            throw new RuntimeException('An installed but disabled question type remained eligible.');
        }
        echo '{}';
        exit;
    }
    throw new RuntimeException('An installed but disabled question type created a processing job.');
}
if ($mode === 'draft') {
    if (!$course || !$teacher) {
        throw new RuntimeException('The synthetic course and teacher must already exist.');
    }
    \core\session\manager::set_user($teacher);
    $job = $DB->get_record('local_rayeshcore_jobs', ['courseid' => $course->id, 'userid' => $teacher->id], '*', MUST_EXIST);
    $quote = source_registry::resolve($course->id, $job->sourceid)->get_content();
    $fingerprint = $DB->get_field('local_rayeshcore_source_revs', 'fingerprint', ['id' => $job->sourceid], MUST_EXIST);
    $configuration = json_decode($job->configuration, true, flags: JSON_THROW_ON_ERROR);
    $artifact = artifact_registry::create_artifact($course->id, $job->packageid, 'quiz', $configuration['title']);
    $revision = artifact_registry::add_revision($course->id, $artifact->id, [
        'kind' => 'quiz_draft', 'sourceRevisionId' => (int) $job->sourceid, 'fingerprint' => $fingerprint,
        'language' => $language, 'coverage' => ['processedBytes' => strlen($quote), 'totalBytes' => strlen($quote)],
        'questions' => [[
            'name' => 'هندسه Geometry', 'qtype' => 'truefalse', 'questiontext' => 'مساحت دایره A = πr²',
            'mark' => 1, 'defaultmark' => 1, 'correctanswer' => true,
            'generalfeedback' => '', 'feedbacktrue' => '', 'feedbackfalse' => '',
            'evidence' => ['sourceRevisionId' => (int) $job->sourceid, 'quote' => $quote],
        ]],
    ], [(int) $job->sourceid]);
    $DB->update_record('local_rayeshcore_jobs', (object) [
        'id' => $job->id, 'state' => 'succeeded', 'revisionid' => $revision->id, 'nextdispatch' => time() + HOURSECS,
    ]);
    echo '{}';
    exit;
}

if ($mode !== 'clean') {
    throw new RuntimeException('Unknown accessibility fixture operation.');
}
if ($course) {
    $DB->delete_records('local_rayeshcore_jobs', ['courseid' => $course->id]);
    foreach ($DB->get_records('local_rayeshcore_packages', ['courseid' => $course->id], '', 'id') as $package) {
        foreach ($DB->get_records('local_rayeshcore_artifacts', ['packageid' => $package->id], '', 'id') as $artifact) {
            foreach ($DB->get_records('local_rayeshcore_artifact_revs', ['artifactid' => $artifact->id], '', 'id') as $revision) {
                $DB->delete_records('local_rayeshcore_publications', ['revisionid' => $revision->id]);
                $DB->delete_records('local_rayeshcore_source_links', ['revisionid' => $revision->id]);
                foreach ($DB->get_records('local_rayeshcore_approvals', ['revisionid' => $revision->id], '', 'id') as $approval) {
                    $DB->delete_records('local_rayeshcore_release_auths', ['approvalid' => $approval->id]);
                    $DB->delete_records('local_rayeshcore_approvals', ['id' => $approval->id]);
                }
                $DB->delete_records('local_rayeshcore_artifact_revs', ['id' => $revision->id]);
            }
            $DB->delete_records('local_rayeshcore_artifacts', ['id' => $artifact->id]);
        }
        $DB->delete_records('local_rayeshcore_packages', ['id' => $package->id]);
    }
    $DB->delete_records('local_rayeshcore_source_revs', ['courseid' => $course->id]);
    delete_course($course, false);
}
if ($teacher) {
    delete_user($teacher);
}
echo '{}';
