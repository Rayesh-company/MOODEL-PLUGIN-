<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_aiquizgen\quiz_publication;
use local_rayeshcore\artifact_registry;
use local_rayeshcore\release_authorization;
use local_rayeshcore\source_registry;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/questionlib.php');

if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    throw new RuntimeException('Run this fixture only in the isolated Rayesh qualification instance.');
}

if (($argv[1] ?? '') === 'publish') {
    [, , $courseid, $userid, $authorizationid, $activate] = $argv;
    $course = get_course((int) $courseid);
    if (!str_starts_with($course->shortname, 'rayesh-recovery-')) {
        throw new RuntimeException('Publication fixture workers require a fixture course.');
    }
    \core\session\manager::set_user(\core_user::get_user((int) $userid));
    try {
        $receipt = quiz_publication::publish((int) $courseid, (int) $authorizationid, activate: (bool) $activate);
        echo json_encode($receipt, JSON_THROW_ON_ERROR);
    } catch (moodle_exception $exception) {
        echo json_encode(['error' => $exception->errorcode], JSON_THROW_ON_ERROR);
    }
    exit;
}

$start = static function (int $courseid, int $userid, int $authorizationid, bool $activate) use ($CFG): array {
    $process = proc_open(
        [PHP_BINARY, __FILE__, 'publish', (string) $courseid, (string) $userid, (string) $authorizationid, $activate ? '1' : '0'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname($CFG->dirroot),
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the publication fixture worker.');
    }
    return [$process, $pipes];
};
$finish = static function (array $worker): stdClass {
    [$process, $pipes] = $worker;
    $out = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    if ($status !== 0 || $error !== '') {
        throw new RuntimeException("Publication fixture worker failed ($status): " . trim($error . "\n" . $out));
    }
    return json_decode($out, false, flags: JSON_THROW_ON_ERROR);
};

$generator = \core\test\testing_util::get_data_generator();
$admin = get_admin();
\core\session\manager::set_user($admin);
$suffix = bin2hex(random_bytes(5));
$course = $generator->create_course(['shortname' => 'rayesh-recovery-' . $suffix]);
$teacher = $generator->create_user(['username' => 'rayesh-recovery-first-' . $suffix]);
$colleague = $generator->create_user(['username' => 'rayesh-recovery-second-' . $suffix]);
$student = $generator->create_user(['username' => 'rayesh-recovery-student-' . $suffix]);
$teacherrole = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
$generator->enrol_user($teacher->id, $course->id, 'editingteacher');
$generator->enrol_user($colleague->id, $course->id, 'editingteacher');
$generator->enrol_user($student->id, $course->id, 'student');

try {
    $resource = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => 'fixture.txt']);
    $resourcecontext = context_module::instance($resource->cmid);
    $file = get_file_storage()->get_file($resourcecontext->id, 'mod_resource', 'content', 0, '/', 'fixture.txt');
    $bank = \core_question\local\bank\question_bank_helper::create_default_open_instance($course, 'Recovery bank');
    $category = question_get_default_category(context_module::instance($bank->id)->id, true);
    $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 1], '*', MUST_EXIST);
    $coursecontext = context_course::instance($course->id);
    \core\session\manager::set_user($teacher);
    $source = source_registry::register($course->id, $resource->cmid, $file->get_id());
    $sourceids = [(int) $source->id];
    $package = artifact_registry::create_package($course->id, 'Publication recovery');
    $artifact = artifact_registry::create_artifact($course->id, $package->id, 'quiz', 'Recovery draft');
    $payload = [
        'kind' => 'quiz_draft', 'sourceRevisionId' => (int) $source->id,
        'questions' => [[
            'qtype' => 'truefalse', 'name' => 'Recovery question', 'questiontext' => 'Is the given statement true?',
            'generalfeedback' => '', 'mark' => 2.5, 'defaultmark' => 2.5,
            'correctanswer' => true, 'feedbacktrue' => 'Correct.', 'feedbackfalse' => 'Review the source.',
            'evidence' => ['sourceRevisionId' => (int) $source->id, 'quote' => $file->get_content()],
        ]],
    ];
    $revision = artifact_registry::add_revision($course->id, $artifact->id, $payload, $sourceids);
    release_authorization::approve($course->id, $revision->id, $revision->contenthash);
    $settings = [
        'title' => 'Recoverable practice quiz', 'sectionid' => (int) $section->id, 'bankcmid' => (int) $bank->id,
        'purpose' => 'practice', 'groupid' => 0, 'timeopen' => 0, 'timeclose' => 0, 'timelimit' => 0,
        'attempts' => 1, 'grade' => 0, 'feedback' => 'after_attempt',
    ];
    $authorization = release_authorization::authorize($course->id, $revision->id, $settings);
    \core\session\manager::set_user($colleague);
    $equivalent = release_authorization::authorize($course->id, $revision->id, $settings);
    if ((int) $equivalent->id === (int) $authorization->id) {
        throw new RuntimeException('Distinct releasers must obtain their own current Release Authorization.');
    }

    \core\session\manager::set_user($teacher);
    $brokenartifact = artifact_registry::create_artifact($course->id, $package->id, 'quiz', 'Rollback recovery draft');
    $brokenpayload = $payload;
    // Simulate an incompatible native question after the first native question has been written.
    $brokenpayload['questions'][] = ['qtype' => 'unsupported_fixture'] + $payload['questions'][0];
    $brokenrevision = artifact_registry::add_revision($course->id, $brokenartifact->id, $brokenpayload, $sourceids);
    release_authorization::approve($course->id, $brokenrevision->id, $brokenrevision->contenthash);
    $brokenauth = release_authorization::authorize($course->id, $brokenrevision->id, $settings);
    $before = $DB->count_records('question_bank_entries', ['questioncategoryid' => $category->id]);
    $failed = $finish($start($course->id, $teacher->id, $brokenauth->id, false));
    if (empty($failed->error) || $DB->count_records('question_bank_entries', ['questioncategoryid' => $category->id]) !== $before
            || $DB->record_exists('quiz', ['course' => $course->id])
            || $DB->record_exists('local_rayeshcore_publications', ['revisionid' => $brokenrevision->id])) {
        throw new RuntimeException('A native question failure left a partial Question Bank entry, quiz or receipt.');
    }

    $first = $start($course->id, $teacher->id, $authorization->id, false);
    $second = $start($course->id, $colleague->id, $equivalent->id, false);
    $hidden = $finish($first);
    $duplicate = $finish($second);
    if (($hidden->status ?? '') !== 'publishing_hidden' || (int) ($duplicate->id ?? 0) !== (int) $hidden->id
            || (int) $duplicate->nativecmid !== (int) $hidden->nativecmid
            || (int) $duplicate->nativeinstanceid !== (int) $hidden->nativeinstanceid
            || $DB->count_records('quiz', ['course' => $course->id]) !== 1) {
        $outcomes = [$hidden->status ?? $hidden->error, $duplicate->status ?? $duplicate->error];
        throw new RuntimeException('Concurrent equivalent authorizations did not converge on one hidden receipt. Outcomes: '
            . implode(', ', $outcomes));
    }
    $visible = static function (int $cmid) use ($course, $student): bool {
        \core_courseformat\base::reset_course_cache($course->id);
        \course_modinfo::clear_instance_cache($course->id);
        return (bool) get_fast_modinfo($course->id, $student->id)->get_cm($cmid)->uservisible;
    };
    if ($visible($hidden->nativecmid)) {
        throw new RuntimeException('An enrolled student could see the staged quiz.');
    }

    \core\session\manager::set_user($admin);
    assign_capability('local/rayeshcore:release', CAP_PROHIBIT, $teacherrole, $coursecontext->id, true);
    $revoked = $finish($start($course->id, $teacher->id, $authorization->id, true));
    if (($revoked->error ?? '') !== 'nopermissions' || $visible($hidden->nativecmid)) {
        throw new RuntimeException('A revoked releaser could activate the staged quiz.');
    }
    unassign_capability('local/rayeshcore:release', $teacherrole, $coursecontext->id);

    \core\session\manager::set_user($teacher);
    $assertdrift = static function (string $field) use ($DB, $course, $teacher, $authorization, $hidden, $finish, $start, $visible) {
        $result = $finish($start($course->id, $teacher->id, $authorization->id, true));
        $receipt = $DB->get_record('local_rayeshcore_publications', ['id' => $hidden->id], '*', MUST_EXIST);
        if (($result->error ?? '') !== 'quizpublicationinvalid' || $receipt->status !== 'publishing_hidden'
                || (int) $receipt->nativecmid !== (int) $hidden->nativecmid || $visible($hidden->nativecmid)) {
            throw new RuntimeException("An altered native $field did not retain the same hidden publication.");
        }
    };
    $reviewflags = $DB->get_field('quiz', 'reviewrightanswer', ['id' => $hidden->nativeinstanceid], MUST_EXIST);
    $DB->set_field('quiz', 'reviewrightanswer', 0, ['id' => $hidden->nativeinstanceid]);
    $assertdrift('feedback setting');
    $DB->set_field('quiz', 'reviewrightanswer', $reviewflags, ['id' => $hidden->nativeinstanceid]);

    $structure = \mod_quiz\quiz_settings::create($hidden->nativeinstanceid)->get_structure();
    $slot = $structure->get_slot_by_number(1);
    $reference = $DB->get_record('question_references', [
        'component' => 'mod_quiz', 'questionarea' => 'slot', 'itemid' => $slot->id,
        'usingcontextid' => context_module::instance($hidden->nativecmid)->id,
    ], '*', MUST_EXIST);
    $pinned = $DB->get_record('question_versions', [
        'questionbankentryid' => $reference->questionbankentryid, 'version' => $reference->version,
    ], '*', MUST_EXIST);
    $original = $DB->get_record('question', ['id' => $pinned->questionid], '*', MUST_EXIST);
    $question = $payload['questions'][0];
    $new = question_bank::get_qtype('truefalse')->save_question($original, (object) [
        'category' => $category->id . ',' . $category->contextid, 'name' => $question['name'],
        'questiontext' => ['text' => $question['questiontext'], 'format' => FORMAT_PLAIN],
        'generalfeedback' => ['text' => $question['generalfeedback'], 'format' => FORMAT_PLAIN],
        'defaultmark' => $question['defaultmark'], 'correctanswer' => (int) $question['correctanswer'],
        'feedbacktrue' => ['text' => $question['feedbacktrue'], 'format' => FORMAT_PLAIN],
        'feedbackfalse' => ['text' => $question['feedbackfalse'], 'format' => FORMAT_PLAIN],
        'status' => \core_question\local\bank\question_version_status::QUESTION_STATUS_READY,
    ]);
    $newversion = $DB->get_record('question_versions', ['questionid' => $new->id], '*', MUST_EXIST);
    if ((int) $newversion->questionbankentryid !== (int) $pinned->questionbankentryid
            || (int) $newversion->version <= (int) $pinned->version) {
        throw new RuntimeException('A later native version is required to exercise pinned version drift.');
    }
    $structure->update_slot_version($slot->id, (int) $newversion->version);
    $assertdrift('pinned version');
    $structure->update_slot_version($slot->id, (int) $pinned->version);

    $trueanswer = $DB->get_field('question_truefalse', 'trueanswer', ['question' => $pinned->questionid], MUST_EXIST);
    $feedback = $DB->get_field('question_answers', 'feedback', ['id' => $trueanswer], MUST_EXIST);
    $DB->set_field('question_answers', 'feedback', 'Altered answer feedback.', ['id' => $trueanswer]);
    $assertdrift('answer feedback');
    $DB->set_field('question_answers', 'feedback', $feedback, ['id' => $trueanswer]);

    $overrides = \mod_quiz\quiz_settings::create($hidden->nativeinstanceid)->get_override_manager();
    $overrideid = $overrides->save_override(['userid' => $student->id, 'timelimit' => 600]);
    $assertdrift('timing override');
    $overrides->delete_overrides_by_id([$overrideid]);

    $published = $finish($start($course->id, $colleague->id, $equivalent->id, true));
    $repeated = $finish($start($course->id, $teacher->id, $authorization->id, true));
    if (($published->status ?? '') !== 'published' || (int) $published->id !== (int) $hidden->id
            || (int) ($repeated->id ?? 0) !== (int) $hidden->id || !$visible($hidden->nativecmid)) {
        throw new RuntimeException('A fresh process did not activate and retry the same native hidden quiz.');
    }

    \core\session\manager::set_user($student);
    $attempt = $generator->get_plugin_generator('mod_quiz')->create_attempt($published->nativeinstanceid, $student->id);
    $instance = \mod_quiz\quiz_attempt::create($attempt->id);
    $questionattempt = $instance->get_question_attempt(1);
    $instance->process_submitted_actions(time(), false, [
        $questionattempt->get_control_field_name('sequencecheck') => (string) $questionattempt->get_sequence_check_count(),
        $questionattempt->get_qt_field_name('answer') => '1',
    ]);
    $instance->process_submit(time(), false);
    $instance->process_grade_submission(time());
    $finished = $DB->get_record('quiz_attempts', ['id' => $attempt->id], '*', MUST_EXIST);
    if ($finished->state !== 'finished' || (float) $finished->sumgrades !== 2.5) {
        throw new RuntimeException('A completed native practice attempt is required to exercise recovery preservation.');
    }

    \core\session\manager::set_user($teacher);
    $settings['title'] = 'Different intended release';
    $distinct = release_authorization::authorize($course->id, $revision->id, $settings);
    $other = $finish($start($course->id, $teacher->id, $distinct->id, false));
    if (($other->status ?? '') !== 'publishing_hidden' || (int) $other->id === (int) $hidden->id || $visible($other->nativecmid)) {
        throw new RuntimeException('A distinct intended release requires its own hidden native identity.');
    }
    $payload['questions'][0]['questiontext'] = 'Does the new revision contain a new question?';
    artifact_registry::add_revision($course->id, $artifact->id, $payload, $sourceids, expectedlatest: $revision->id);
    $stale = $finish($start($course->id, $teacher->id, $distinct->id, true));
    $oldretry = $finish($start($course->id, $teacher->id, $authorization->id, true));
    $retained = $DB->get_record('quiz_attempts', ['id' => $attempt->id], '*', MUST_EXIST);
    if (($stale->error ?? '') !== 'releasechanged' || $visible($other->nativecmid) || !$visible($hidden->nativecmid)
            || (($oldretry->error ?? '') !== 'releasechanged' && (int) $oldretry->id !== (int) $published->id)
            || $retained != $finished || $DB->count_records('quiz', ['course' => $course->id]) !== 2) {
        throw new RuntimeException('Stale activation did not preserve the hidden and already attempted native quizzes.');
    }
    echo "Native publication recovery fixture passed.\n";
} finally {
    \core\session\manager::set_user($admin);
    foreach ($DB->get_records('local_rayeshcore_packages', ['courseid' => $course->id], '', 'id') as $fixturepackage) {
        foreach ($DB->get_records('local_rayeshcore_artifacts', ['packageid' => $fixturepackage->id], '', 'id') as $fixtureartifact) {
            foreach ($DB->get_records('local_rayeshcore_artifact_revs', ['artifactid' => $fixtureartifact->id], '', 'id') as $fixture) {
                $DB->delete_records('local_rayeshcore_publications', ['revisionid' => $fixture->id]);
                $approvalid = $DB->get_field('local_rayeshcore_approvals', 'id', ['revisionid' => $fixture->id]);
                if ($approvalid) {
                    $DB->delete_records('local_rayeshcore_release_auths', ['approvalid' => $approvalid]);
                }
                $DB->delete_records('local_rayeshcore_approvals', ['revisionid' => $fixture->id]);
                $DB->delete_records('local_rayeshcore_artifact_revs', ['id' => $fixture->id]);
            }
            $DB->delete_records('local_rayeshcore_artifacts', ['id' => $fixtureartifact->id]);
        }
        $DB->delete_records('local_rayeshcore_packages', ['id' => $fixturepackage->id]);
    }
    $DB->delete_records_select('local_rayeshcore_source_links',
        'sourceid IN (SELECT id FROM {local_rayeshcore_source_revs} WHERE courseid = ?)', [$course->id]);
    $DB->delete_records('local_rayeshcore_source_revs', ['courseid' => $course->id]);
    delete_course($course, false);
    delete_user($student);
    delete_user($colleague);
    delete_user($teacher);
}
