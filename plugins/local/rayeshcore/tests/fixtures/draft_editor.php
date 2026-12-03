<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use local_rayeshcore\artifact_registry;
use local_rayeshcore\draft_editor;
use local_rayeshcore\source_registry;

define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');

if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    throw new RuntimeException('Run this fixture only in the isolated Rayesh qualification instance.');
}

if (!class_exists(draft_editor::class)) {
    fwrite(STDERR, "Studio cannot edit a persisted quiz draft.\n");
    exit(1);
}

$generator = \core\test\testing_util::get_data_generator();
\core\session\manager::set_user(get_admin());
$suffix = bin2hex(random_bytes(5));
$course = $generator->create_course(['shortname' => 'rayesh-draft-edit-' . $suffix]);
$teacher = $generator->create_user(['username' => 'rayesh-draft-editor-' . $suffix]);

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
    $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
    $resource = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => 'source.txt']);
    $context = \context_module::instance($resource->cmid);
    $file = get_file_storage()->get_file($context->id, 'mod_resource', 'content', 0, '/', 'source.txt');
    \core\session\manager::set_user($teacher);
    $source = source_registry::register($course->id, $resource->cmid, $file->get_id());
    $package = artifact_registry::create_package($course->id, 'Fixture Learning Package');
    $artifact = artifact_registry::create_artifact($course->id, $package->id, 'quiz', 'Fixture quiz draft');
    $quote = $file->get_content();
    $question = [
        'name' => 'First question',
        'qtype' => 'truefalse',
        'questiontext' => 'Original question',
        'mark' => 1,
        'defaultmark' => 1,
        'correctanswer' => true,
        'generalfeedback' => 'Check the source.',
        'feedbacktrue' => 'Correct.',
        'feedbackfalse' => 'Incorrect.',
        'evidence' => ['sourceRevisionId' => (int) $source->id, 'quote' => $quote],
    ];
    $original = artifact_registry::add_revision($course->id, $artifact->id, [
        'kind' => 'quiz_draft', 'sourceRevisionId' => (int) $source->id, 'fingerprint' => $source->fingerprint,
        'language' => 'en', 'coverage' => ['processedBytes' => strlen($quote), 'totalBytes' => strlen($quote)],
        'questions' => [$question, array_replace($question, ['name' => 'Second question'])],
    ], [(int) $source->id]);
    $fields = array_map(static fn(array $field): string => $field['value'], draft_editor::fields($question));
    $fields['questiontext'] = 'Teacher clarification';
    $fields['mark'] = '2.5';
    $fields['correctanswer'] = '0';
    $formatted = array_replace($fields, ['questiontext' => "Copied text\vwith a vertical tab"]);
    $expectfailure(
        static fn() => draft_editor::edit_question($course->id, $original->id, 0, $formatted),
        'draftedit_invalid',
    );
    $edited = draft_editor::edit_question($course->id, $original->id, 0, $fields);
    $current = draft_editor::read($course->id, $edited->id)['draft']['questions'][0];
    if ($current['questiontext'] !== 'Teacher clarification' || $current['mark'] !== 2.5
            || $current['defaultmark'] !== 2.5 || $current['correctanswer'] !== false
            || $current['evidence'] !== $question['evidence']
            || draft_editor::read($course->id, $original->id)['draft']['questions'][0] !== $question) {
        throw new RuntimeException('Editing did not preserve the source evidence, mark or historical revision.');
    }
    $expectfailure(
        static fn() => draft_editor::edit_question($course->id, $original->id, 0, $fields),
        'draftedit_conflict',
    );
    $regenerated = array_replace($question, ['questiontext' => 'A newly generated question']);
    $expectfailure(
        static fn() => draft_editor::apply_regeneration($course->id, $original->id, 0, $regenerated),
        'draftedit_conflict',
    );
    $next = draft_editor::apply_regeneration($course->id, $edited->id, 1, $regenerated);
    $updated = draft_editor::read($course->id, $next->id)['draft']['questions'];
    if ($updated[0] !== $current || $updated[1]['questiontext'] !== 'A newly generated question'
            || $updated[1]['name'] !== 'Second question') {
        throw new RuntimeException('Regeneration did not preserve the other edited question.');
    }
    $removed = draft_editor::remove_question($course->id, $next->id, 1);
    if (draft_editor::read($course->id, $removed->id)['draft']['questions'] !== [$current]) {
        throw new RuntimeException('Removing one question changed the retained question.');
    }
    $expectfailure(static fn() => draft_editor::remove_question($course->id, $removed->id, 0), 'draftedit_lastquestion');
    if (array_map('intval', array_keys(draft_editor::history($course->id, $original->id))) !== [
        (int) $removed->id, (int) $next->id, (int) $edited->id, (int) $original->id,
    ] || $DB->record_exists_select(
        'local_rayeshcore_publications',
        'revisionid IN (SELECT id FROM {local_rayeshcore_artifact_revs} WHERE artifactid = ?)',
        [$artifact->id],
    )) {
        throw new RuntimeException('Draft changes did not retain history or created a publication.');
    }
    $choiceartifact = artifact_registry::create_artifact($course->id, $package->id, 'quiz', 'Fixture choice draft');
    $choice = array_replace(array_diff_key($question, array_flip(['correctanswer', 'feedbacktrue', 'feedbackfalse'])), [
        'qtype' => 'multichoice',
        'answers' => [
            ['text' => 'First', 'iscorrect' => true, 'feedback' => ''],
            ['text' => 'Second', 'iscorrect' => false, 'feedback' => ''],
        ],
    ]);
    $choicepayload = draft_editor::read($course->id, $removed->id)['draft'];
    $choicepayload['questions'] = [$choice];
    $choicerevision = artifact_registry::add_revision($course->id, $choiceartifact->id, $choicepayload, [(int) $source->id]);
    $choicefields = array_map(static fn(array $field): string => $field['value'], draft_editor::fields($choice));
    $choicefields['answer_1'] = ' first ';
    $expectfailure(
        static fn() => draft_editor::edit_question($course->id, $choicerevision->id, 0, $choicefields),
        'draftedit_invalid',
    );
    echo "Draft editor fixture passed.\n";
} finally {
    \core\session\manager::set_user(get_admin());
    foreach ($DB->get_records('local_rayeshcore_packages', ['courseid' => $course->id], '', 'id') as $package) {
        foreach ($DB->get_records('local_rayeshcore_artifacts', ['packageid' => $package->id], '', 'id') as $artifact) {
            $DB->delete_records('local_rayeshcore_artifact_revs', ['artifactid' => $artifact->id]);
            $DB->delete_records('local_rayeshcore_artifacts', ['id' => $artifact->id]);
        }
        $DB->delete_records('local_rayeshcore_packages', ['id' => $package->id]);
    }
    $DB->delete_records_select('local_rayeshcore_source_links',
        'sourceid IN (SELECT id FROM {local_rayeshcore_source_revs} WHERE courseid = ?)', [$course->id]);
    $DB->delete_records('local_rayeshcore_source_revs', ['courseid' => $course->id]);
    delete_course($course, false);
    delete_user($teacher);
}
