<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_aiquizgen\quiz_publication;
use local_rayeshcore\artifact_registry;
use local_rayeshcore\course_jobs;
use local_rayeshcore\course_knowledge;
use local_rayeshcore\processing_client;
use local_rayeshcore\release_authorization;
use local_rayeshcore\source_registry;
use local_rayeshcore\transcript_editor;
use local_rayeshcore\transcript_files;
use local_rayeshcore\transcript_publication;
use mod_quiz\quiz_attempt;
use mod_rayeshassistant\answer;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/mod/quiz/locallib.php');
require_once($CFG->libdir . '/gradelib.php');
require_once($CFG->libdir . '/questionlib.php');

$endpoint = getenv('RAYESH_FIXTURE_PROCESSING_URL');
$token = getenv('RAYESH_FIXTURE_PROCESSING_SECRET');
$corpus = getenv('RAYESH_FIXTURE_MEDIA_DIR');
if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD') || !$token || !$corpus
        || $endpoint !== 'https://host.docker.internal:18446') {
    throw new RuntimeException('Run this pilot only in the isolated Moodle and processing environment.');
}
$host = gethostbyname('host.docker.internal');
if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
    throw new RuntimeException('The local processing test bridge did not resolve.');
}
$octets = explode('.', $host);
$cidr = $octets[0] . '.' . $octets[1] . '.0.0/16';
$CFG->curlsecurityblockedhosts = implode("\n", array_diff(explode("\n", $CFG->curlsecurityblockedhosts ?? ''), [$cidr]));
$CFG->curlsecurityallowedport .= "\n18446";
$manifest = json_decode(file_get_contents($corpus . '/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
$clip = array_column($manifest['recordings'], null, 'id')['mixed-gradient'];
$wav = file_get_contents($corpus . '/mixed-gradient.wav', length: 2 * 1024 * 1024 + 1);
$CFG->forced_plugin_settings['local_rayeshcore'] = array_replace($CFG->forced_plugin_settings['local_rayeshcore'] ?? [], [
    'processing_endpoint' => $endpoint, 'processing_secret' => $token,
    'synthetic_media_enabled' => 1, 'synthetic_media_hashes' => $clip['sha256'],
]);
$CFG->forced_plugin_settings['tool_recyclebin']['coursebinenable'] = 0;

$check = static function (bool $valid, string $message): void {
    if (!$valid) {
        throw new RuntimeException($message);
    }
};
$check(strlen($wav) === $clip['bytes'] && hash('sha256', $wav) === $clip['sha256'], 'Pilot recording is not the reviewed corpus copy.');
$wait = static function (int $id) use ($DB, $check): array {
    $start = hrtime(true);
    do {
        $DB->set_field('local_rayeshcore_jobs', 'nextdispatch', time(), ['id' => $id]);
        course_jobs::run_pending();
        $row = $DB->get_record('local_rayeshcore_jobs', ['id' => $id], '*', MUST_EXIST);
        if (!course_jobs::cancellable($row->state)) {
            break;
        }
        usleep(100_000);
    } while (hrtime(true) - $start < 30_000_000_000);
    $check($row->state === 'succeeded' && $row->backendid && $row->revisionid,
        'The pilot job did not reach validated success in 30 seconds. State: ' . $row->state);
    return [$row, (int) round((hrtime(true) - $start) / 1_000_000)];
};

$generator = \core\test\testing_util::get_data_generator();
$admin = get_admin();
\core\session\manager::set_user($admin);
$course = $generator->create_course(['shortname' => 'rayesh-phase-one-' . bin2hex(random_bytes(6))]);
$teacher = $generator->create_user();
$reviewer = $generator->create_user();
$learner = $generator->create_user();
$outsider = $generator->create_user();
$users = [$teacher, $reviewer, $learner, $outsider];
$storage = get_file_storage();
$start = hrtime(true);

try {
    foreach ([$teacher, $reviewer] as $staff) {
        $generator->enrol_user($staff->id, $course->id, 'editingteacher');
    }
    foreach ([$learner, $outsider] as $student) {
        $generator->enrol_user($student->id, $course->id, 'student');
    }
    $group = $generator->create_group(['courseid' => $course->id]);
    groups_add_member($group, $learner);
    $availability = json_encode(\core_availability\tree::get_root_json([
        \availability_group\condition::get_json($group->id),
    ]), JSON_THROW_ON_ERROR);
    $original = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => 'lecture.wav']);
    $originalcontext = context_module::instance($original->cmid);
    $storage->get_file($originalcontext->id, 'mod_resource', 'content', 0, '/', 'lecture.wav')->delete();
    $recording = $storage->create_file_from_string([
        'contextid' => $originalcontext->id, 'component' => 'mod_resource', 'filearea' => 'content', 'itemid' => 0,
        'filepath' => '/', 'filename' => 'lecture.wav', 'mimetype' => 'audio/wav', 'sortorder' => 1,
    ], $wav);
    $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 1], '*', MUST_EXIST);
    $bank = \core_question\local\bank\question_bank_helper::create_default_open_instance($course, 'Pilot question bank');
    question_get_default_category(context_module::instance($bank->id)->id, true);

    \core\session\manager::set_user($teacher);
    $source = source_registry::register($course->id, $original->cmid, $recording->get_id());
    $package = artifact_registry::create_package($course->id, 'Mixed-language lecture pilot');
    $mediaid = course_jobs::enqueue_media($course->id, $source->id, bin2hex(random_bytes(24)), $package->id,
        'Reviewed lecture', 'fa', 0, 0);
    [$media, $mediams] = $wait($mediaid);
    $transcript = transcript_editor::read($course->id, (int) $media->revisionid)['draft'];
    $check($transcript['segments'] == $clip['segments'] && $transcript['coverage']['missingRanges'] === $clip['missingRanges'],
        'The detached worker changed expected terms, segment timing or missing coverage.');
    $fields = [];
    foreach ($transcript['segments'] as $index => $segment) {
        $fields["segment{$index}language"] = $segment['language'];
        $fields["segment{$index}text"] = $segment['text'];
    }
    foreach ($transcript['coverage']['missingRanges'] as $index => $gap) {
        $fields["gap{$index}language"] = 'fa';
        $fields["gap{$index}text"] = '';
    }
    $approvedtext = 'Gradient descent uses a learning rate to choose the step size.';
    $fields['segment1text'] = $approvedtext;
    $reviewed = transcript_editor::save($course->id, (int) $media->revisionid, $fields);
    \core\session\manager::set_user($reviewer);
    release_authorization::approve($course->id, $reviewed->id, $reviewed->contenthash, 'transcript');
    $publication = transcript_publication::publish($course->id, $reviewed->id, 'Accessible lecture transcript', $section->id, 0);
    $index = course_knowledge::index($course->id, $publication->id);
    $check($index->state === 'ready', 'The approved native release did not become searchable.');

    \core\session\manager::set_user($teacher);
    $transcriptcontext = context_module::instance($publication->nativecmid);
    $textfile = $storage->get_file($transcriptcontext->id, 'mod_resource', 'content', 0, '/', transcript_files::TEXT);
    $captions = $storage->get_file($transcriptcontext->id, 'mod_resource', 'content', 0, '/', transcript_files::CAPTIONS);
    $check($textfile && $captions && str_contains($textfile->get_content(), $approvedtext)
        && str_starts_with($captions->get_content(), "WEBVTT\n"), 'Native transcript or WebVTT is missing the reviewed material.');
    $textsource = source_registry::register($course->id, (int) $publication->nativecmid, (int) $textfile->get_id());
    $quizid = course_jobs::enqueue($course->id, $textsource->id, bin2hex(random_bytes(24)), $package->id, [
        'title' => 'Lecture assessment', 'language' => 'en', 'count' => 1, 'types' => ['truefalse'],
    ]);
    [$quizjob, $quizms] = $wait($quizid);
    $quizrevision = artifact_registry::get_revision($course->id, (int) $quizjob->revisionid);
    $quizdraft = json_decode($quizrevision->payloadjson, true, flags: JSON_THROW_ON_ERROR);
    $check($quizdraft['sourceRevisionId'] === (int) $textsource->id
        && str_contains($textfile->get_content(), $quizdraft['questions'][0]['evidence']['quote']),
        'The quiz worker failed to bind exact evidence to the released native transcript.');
    \core\session\manager::set_user($reviewer);
    release_authorization::approve($course->id, $quizrevision->id, $quizrevision->contenthash);
    $now = time();
    $authorization = release_authorization::authorize($course->id, $quizrevision->id, [
        'title' => 'Lecture assessment', 'sectionid' => (int) $section->id, 'bankcmid' => (int) $bank->id,
        'purpose' => 'graded', 'groupid' => (int) $group->id, 'timeopen' => $now - 60, 'timeclose' => $now + 1800,
        'timelimit' => 600, 'attempts' => 1, 'grade' => 10, 'feedback' => 'after_close',
    ]);
    $quiz = quiz_publication::publish($course->id, $authorization->id);
    $assistant = add_moduleinfo((object) [
        'course' => $course->id, 'section' => 1, 'modulename' => 'rayeshassistant',
        'module' => $DB->get_field('modules', 'id', ['name' => 'rayeshassistant'], MUST_EXIST),
        'name' => 'Lecture study assistant', 'visible' => 1, 'visibleoncoursepage' => 1,
        'availability' => $availability, 'sourceids' => [(int) $publication->id], 'retentiondays' => 0,
    ], $course);
    $cmid = (int) $assistant->coursemodule;
    \core\session\manager::set_user($outsider);
    $check(!get_fast_modinfo($course->id)->get_cm($cmid)->uservisible
        && !get_fast_modinfo($course->id)->get_cm($quiz->nativecmid)->uservisible,
        'Native audience restrictions exposed the assessment or Assistant to the wrong group.');
    try {
        $denied = answer::ask($cmid, 'Gradient descent learning rate');
        $check(empty($denied['citations']) && $denied['status'] === 'unavailable',
            'A direct Assistant answer bypassed the native availability rules.');
    } catch (moodle_exception $exception) {
        $check(in_array($exception->errorcode,
            ['activityiscurrentlyhidden', 'requireloginerror', 'activityunavailable', 'redirecterrordetected'], true),
            'Unexpected group denial response: ' . $exception->errorcode);
    }

    \core\session\manager::set_user($learner);
    $questiontext = 'Gradient descent learning rate';
    $blocked = answer::ask($cmid, $questiontext);
    $check($blocked === ['status' => 'protected', 'mode' => 'explain', 'citations' => []], 'An available graded attempt leaked citations.');
    $attempt = $generator->get_plugin_generator('mod_quiz')->create_attempt($quiz->nativeinstanceid, $learner->id);
    $check(answer::ask($cmid, $questiontext) === $blocked, 'A running graded attempt leaked citations.');
    $attemptobj = quiz_attempt::create($attempt->id);
    $q = $attemptobj->get_question_attempt(1);
    $attemptobj->process_submitted_actions(time(), false, [
        'slots' => '1', $q->get_control_field_name('sequencecheck') => (string) $q->get_sequence_check_count(),
        $q->get_qt_field_name('answer') => !empty($quizdraft['questions'][0]['correctanswer']) ? '1' : '0',
    ]);
    $attemptobj->process_submit(time(), false);
    $attemptobj->process_grade_submission(time());
    $grade = grade_get_grades($course->id, 'mod', 'quiz', $quiz->nativeinstanceid, $learner->id);
    $mark = $grade->items[0]->grades[$learner->id]->grade ?? null;
    $check(quiz_attempt::create($attempt->id)->is_finished() && (float) $mark === 10.0,
        'The real learner Quiz did not finish and produce the expected native Gradebook mark.');

    $answerstart = hrtime(true);
    $result = answer::ask($cmid, $questiontext);
    $answerms = (int) round((hrtime(true) - $answerstart) / 1_000_000);
    $citation = $result['citations'][0] ?? [];
    $check($result['status'] === 'grounded' && ($citation['text'] ?? '') === $approvedtext
        && $citation['publicationId'] === (int) $publication->id && $citation['sourceRevisionId'] === (int) $source->id
        && $citation['artifactRevisionId'] === (int) $reviewed->id && $citation['startMs'] === $clip['segments'][1]['startMs']
        && $citation['endMs'] === $clip['segments'][1]['endMs'], 'The Assistant failed to cite the reviewed exact lecture anchor.');
    $CFG->forced_plugin_settings['local_rayeshcore']['processing_endpoint'] = 'https://host.docker.internal:1';
    try {
        $outage = answer::ask($cmid, $questiontext);
        $check($outage['status'] === 'unavailable' && !$outage['citations'], 'A processing outage broadened the Assistant result.');
    } finally {
        $CFG->forced_plugin_settings['local_rayeshcore']['processing_endpoint'] = $endpoint;
    }
    $check(answer::ask($cmid, $questiontext) === $result, 'The same allowed citation failed to recover after the outage.');
    echo json_encode(['status' => 'passed', 'attemptFinished' => true, 'gradebookMark' => (float) $mark,
        'languageMix' => 'fa-en', 'audioBytes' => strlen($wav),
        'segments' => count($transcript['segments']), 'missingRanges' => count($transcript['coverage']['missingRanges']),
        'assessmentProtected' => true, 'alsoDeniedOutsideGroup' => true, 'outageRecovered' => true,
        'citationWindowMs' => [$citation['startMs'], $citation['endMs']],
        'timingsMs' => ['media' => $mediams, 'quiz' => $quizms, 'citation' => $answerms,
            'total' => (int) round((hrtime(true) - $start) / 1_000_000)]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
} finally {
    \core\session\manager::set_user($admin);
    foreach ($DB->get_records(course_knowledge::TABLE, ['courseid' => $course->id]) as $index) {
        course_knowledge::revoke_snapshot($index);
    }
    $DB->delete_records(course_knowledge::TABLE, ['courseid' => $course->id]);
    foreach ($DB->get_records('local_rayeshcore_jobs', ['courseid' => $course->id]) as $job) {
        if (preg_match('/\A[\da-f-]{36}\z/', $job->processingorigin ?? '')) {
            processing_client::erase_submission($job->requestkey, $job->processingorigin);
        }
    }
    $DB->delete_records('local_rayeshcore_jobs', ['courseid' => $course->id]);
    foreach ($DB->get_records('local_rayeshcore_packages', ['courseid' => $course->id]) as $package) {
        foreach ($DB->get_records('local_rayeshcore_artifacts', ['packageid' => $package->id]) as $artifact) {
            foreach ($DB->get_records('local_rayeshcore_artifact_revs', ['artifactid' => $artifact->id]) as $revision) {
                foreach ($DB->get_records('local_rayeshcore_approvals', ['revisionid' => $revision->id]) as $approval) {
                    $DB->delete_records('local_rayeshcore_release_auths', ['approvalid' => $approval->id]);
                }
                $DB->delete_records('local_rayeshcore_publications', ['revisionid' => $revision->id]);
                $DB->delete_records('local_rayeshcore_approvals', ['revisionid' => $revision->id]);
                $DB->delete_records('local_rayeshcore_source_links', ['revisionid' => $revision->id]);
            }
            $DB->delete_records('local_rayeshcore_artifact_revs', ['artifactid' => $artifact->id]);
        }
        $DB->delete_records('local_rayeshcore_artifacts', ['packageid' => $package->id]);
    }
    $DB->delete_records('local_rayeshcore_packages', ['courseid' => $course->id]);
    $DB->delete_records('local_rayeshcore_source_revs', ['courseid' => $course->id]);
    delete_course($course, false);
    foreach ($users as $user) {
        delete_user($user);
    }
}
