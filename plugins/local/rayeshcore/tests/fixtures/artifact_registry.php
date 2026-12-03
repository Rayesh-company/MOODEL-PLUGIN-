<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/questionlib.php');

if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
    || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    throw new RuntimeException('Run this fixture only in the isolated Rayesh qualification instance.');
}

if (!class_exists(\local_rayeshcore\artifact_registry::class)) {
    fwrite(STDERR, "Studio cannot create an Artifact Revision.\n");
    exit(1);
}

$generator = \core\test\testing_util::get_data_generator();
\core\session\manager::set_user(get_admin());
$suffix = bin2hex(random_bytes(5));
$course = $generator->create_course(['shortname' => 'rayesh-artifact-' . $suffix]);
$othercourse = $generator->create_course(['shortname' => 'rayesh-other-artifact-' . $suffix]);
$teacher = $generator->create_user(['username' => 'rayesh-author-' . $suffix]);
$student = $generator->create_user(['username' => 'rayesh-reader-' . $suffix]);
$generator->enrol_user($teacher->id, $course->id, 'editingteacher');
$generator->enrol_user($teacher->id, $othercourse->id, 'editingteacher');
$generator->enrol_user($student->id, $course->id, 'student');
$resource = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => 'context.txt']);
$context = \context_module::instance($resource->cmid);
$file = get_file_storage()->get_file($context->id, 'mod_resource', 'content', 0, '/', 'context.txt');

$expectfailure = static function (callable $call, string $code): void {
    try {
        $call();
    } catch (\moodle_exception $exception) {
        if ($exception->errorcode !== $code) {
            throw $exception;
        }
        return;
    }
    throw new RuntimeException("Expected $code.");
};

try {
    \core\session\manager::set_user($teacher);
    $source = \local_rayeshcore\source_registry::register($course->id, $resource->cmid, $file->get_id());
    $package = \local_rayeshcore\artifact_registry::create_package($course->id, 'Fixture Learning Package');
    $artifact = \local_rayeshcore\artifact_registry::create_artifact($course->id, $package->id, 'quiz', 'Fixture quiz');
    $first = \local_rayeshcore\artifact_registry::add_revision($course->id, $artifact->id, ['title' => 'First'], [(int) $source->id]);
    $second = \local_rayeshcore\artifact_registry::add_revision($course->id, $artifact->id, ['title' => 'Second']);
    $read = \local_rayeshcore\artifact_registry::get_revision($course->id, $first->id);
    if ($read->payloadjson !== '{"title":"First"}' || $read->sourcejson !== '[' . $source->id . ']'
        || (int) $second->revisionno !== 2 || $first->contenthash === $second->contenthash) {
        throw new RuntimeException('Adding a revision changed history or lost source provenance.');
    }
    $expectfailure(
        static fn() => \local_rayeshcore\artifact_registry::get_revision($othercourse->id, $first->id),
        'artifactunavailable',
    );

    $bank = \core_question\local\bank\question_bank_helper::create_default_open_instance($course, 'Fixture bank');
    $category = question_get_default_category(\context_module::instance($bank->id)->id, true);
    $question = \local_aiquizgen\quiz_builder::create_question($course->id, $category, [
        'name' => 'Legacy question',
        'qtype' => 'truefalse',
        'questiontext' => 'Two plus two equals four.',
        'correctanswer' => true,
    ]);
    $quiz = \local_aiquizgen\quiz_builder::create_quiz_with_questions($course->id, 'Historical native quiz', [$question]);
    $differentquestion = \local_aiquizgen\quiz_builder::create_question($course->id, $category, [
        'name' => 'Different question',
        'qtype' => 'truefalse',
        'questiontext' => 'Three plus three equals six.',
        'correctanswer' => true,
    ]);
    \local_aiquizgen\quiz_builder::create_quiz_with_questions($course->id, 'Additional native quiz', [$differentquestion]);
    $legacy = (object) [
        'courseid' => $course->id,
        'userid' => $teacher->id,
        'status' => 'published',
        'quizid' => $quiz['quizid'],
        'timecreated' => time(),
        'timemodified' => time(),
    ];
    $sessionid = $DB->insert_record('local_aiquizgen_sessions', $legacy);
    $legacy->courseid = $othercourse->id;
    $foreignsessionid = $DB->insert_record('local_aiquizgen_sessions', $legacy);
    $legacyquestion = (object) [
        'sessionid' => $sessionid,
        'qtype' => 'truefalse',
        'questiontext' => 'Two plus two equals four.',
        'questiondata' => '{}',
        'moodlequestionid' => $question,
        'timecreated' => time(),
        'timemodified' => time(),
    ];
    $legacyquestionid = $DB->insert_record('local_aiquizgen_questions', $legacyquestion);
    $legacyquestion->moodlequestionid = $differentquestion;
    $DB->insert_record('local_aiquizgen_questions', $legacyquestion);
    $nativebefore = $DB->get_record('quiz', ['id' => $quiz['quizid']], '*', MUST_EXIST);
    $migration = __DIR__ . '/../../db/schema/2026120101.xml';
    if (!is_file($migration)) {
        throw new RuntimeException('The 0101 migration must retain an immutable schema definition.');
    }
    $task = \core\task\manager::get_scheduled_task(\local_rayeshcore\task\import_legacy_quizzes::class);
    if (!$task) {
        throw new RuntimeException('Legacy import must remain scheduled during the cutover.');
    }
    $task->execute();
    $task->execute();
    $history = \local_rayeshcore\artifact_registry::legacy_history($course->id);
    if (count($history) !== 1 || (int) $history[0]->nativecmid !== (int) $quiz['cmid']
        || (int) $history[0]->nativeinstanceid !== (int) $quiz['quizid'] || $history[0]->approvalid !== null) {
        throw new RuntimeException('Historical metadata import was not additive and idempotent.');
    }
    $imported = \local_rayeshcore\artifact_registry::get_revision($course->id, $history[0]->revisionid);
    $metadata = json_decode($imported->payloadjson, true, flags: JSON_THROW_ON_ERROR);
    if ($imported->provenance !== 'legacy_unverified' || $imported->sourcejson !== '[]' || count($metadata['questions']) !== 1
        || $metadata['questions'][0]['legacy_question_id'] !== (int) $legacyquestionid
        || $metadata['questions'][0]['native_question_id'] !== (int) $question
        || $DB->get_record('quiz', ['id' => $quiz['quizid']], '*', MUST_EXIST) != $nativebefore
        || $DB->record_exists('local_rayeshcore_artifacts', ['legacysessionid' => $foreignsessionid])
    ) {
        throw new RuntimeException('Imported metadata misrepresented provenance, question linkage, or native identity.');
    }
    \core\session\manager::set_user(get_admin());
    $editingrole = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
    assign_capability('mod/quiz:view', CAP_PROHIBIT, $editingrole, \context_module::instance($quiz['cmid'])->id);
    \core\session\manager::set_user($teacher);
    if (\local_rayeshcore\artifact_registry::legacy_history($course->id) !== []) {
        throw new RuntimeException('Historical links must respect the current native quiz capability.');
    }
    $expectfailure(
        static fn() => \local_rayeshcore\artifact_registry::get_revision($course->id, $history[0]->revisionid),
        'artifactunavailable',
    );
    \core\session\manager::set_user($student);
    $expectfailure(static fn() => \local_rayeshcore\artifact_registry::legacy_history($course->id), 'nopermissions');
    echo "Artifact Registry fixture passed.\n";
} finally {
    \core\session\manager::set_user(get_admin());
    foreach ([$course, $othercourse] as $fixturecourse) {
        foreach ($DB->get_records('local_rayeshcore_packages', ['courseid' => $fixturecourse->id]) as $package) {
            foreach ($DB->get_records('local_rayeshcore_artifacts', ['packageid' => $package->id]) as $artifact) {
                foreach ($DB->get_records('local_rayeshcore_artifact_revs', ['artifactid' => $artifact->id]) as $revision) {
                    $DB->delete_records('local_rayeshcore_publications', ['revisionid' => $revision->id]);
                    $DB->delete_records('local_rayeshcore_artifact_revs', ['id' => $revision->id]);
                }
                $DB->delete_records('local_rayeshcore_artifacts', ['id' => $artifact->id]);
            }
            $DB->delete_records('local_rayeshcore_packages', ['id' => $package->id]);
        }
        foreach ($DB->get_records('local_aiquizgen_sessions', ['courseid' => $fixturecourse->id]) as $session) {
            $DB->delete_records('local_aiquizgen_questions', ['sessionid' => $session->id]);
            $DB->delete_records('local_aiquizgen_sessions', ['id' => $session->id]);
        }
        $DB->delete_records_select('local_rayeshcore_source_links',
            'sourceid IN (SELECT id FROM {local_rayeshcore_source_revs} WHERE courseid = ?)', [$fixturecourse->id]);
        $DB->delete_records('local_rayeshcore_source_revs', ['courseid' => $fixturecourse->id]);
        delete_course($fixturecourse, false);
    }
    delete_user($student);
    delete_user($teacher);
}
