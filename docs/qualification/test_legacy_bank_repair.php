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
require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->dirroot . '/course/modlib.php');

if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    cli_error('Run this test only on an isolated Rayesh qualification copy.');
}

/**
 * Execute the actual plugin CLI in a separate request.
 *
 * @param string $script plugin CLI script
 * @param array $options command-line arguments
 * @return array exit code and standard output
 */
function local_aiquizgen_repair_fixture_command(string $script, array $options): array {
    $command = array_merge([PHP_BINARY, __DIR__ . '/../../cli/' . $script], $options);
    $process = proc_open($command, [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not run the plugin CLI.');
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return [proc_close($process), $output];
}

/**
 * Read the current preservation manifest through the supported CLI.
 *
 * @param int $courseid fixture course ID
 * @return array course manifest
 */
function local_aiquizgen_repair_fixture_snapshot(int $courseid): array {
    [$status, $output] = local_aiquizgen_repair_fixture_command('preservation_baseline.php', ["--courseid=$courseid"]);
    if ($status !== 0) {
        throw new RuntimeException('Could not capture the preservation manifest.');
    }
    return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
}

$admin = get_admin();
\core\session\manager::set_user($admin);
$course = $DB->get_record('course', ['shortname' => 'RAYESH-QUALIFICATION-LEGACY'], '*', MUST_EXIST);
$nativecourseid = $DB->get_field('course', 'id', ['shortname' => 'RAYESH-QUALIFICATION-NATIVE'], MUST_EXIST);
$source = \core\context\course::instance($course->id);
$category = $DB->get_record('question_categories', ['contextid' => $source->id, 'parent' => 0], '*', MUST_EXIST);
$questionids = $DB->get_fieldset_sql(
    'SELECT v.questionid
       FROM {question_versions} v
       JOIN {question_bank_entries} b ON b.id = v.questionbankentryid
      WHERE b.questioncategoryid = ?
      ORDER BY v.id',
    [$category->id]
);
if (count($questionids) !== 2 || $DB->record_exists('qbank', ['course' => $course->id, 'name' => 'Synthetic repair bank'])) {
    cli_error('Start from a fresh pre-transfer legacy fixture with two versions and a separate native fixture.');
}

$bank = \core_question\local\bank\question_bank_helper::create_default_open_instance($course, 'Synthetic repair bank');
$destination = \core\context\module::instance($bank->id);
$top = question_get_top_category($destination->id, true);
$storage = get_file_storage();
foreach ($questionids as $questionid) {
    $storage->create_file_from_string([
        'contextid' => $source->id,
        'component' => 'question',
        'filearea' => 'questiontext',
        'itemid' => $questionid,
        'filepath' => '/',
        'filename' => 'fixture.txt',
    ], "Synthetic attachment $questionid");
    \core_tag_tag::set_item_tags('core_question', 'question', $questionid, $source, ['Synthetic repair tag']);
}

$before = local_aiquizgen_repair_fixture_snapshot($course->id);
$nativebefore = local_aiquizgen_repair_fixture_snapshot($nativecourseid);
if ($before['integrity']['bank_entry_in_non_module_context'] !== 1) {
    cli_error('The legacy category must reproduce the non-module-context error.');
}
$options = ["--courseid=$course->id", "--categoryid=$category->id", "--bankcmid=$bank->id", "--operatorid=$admin->id"];
[$status, $output] = local_aiquizgen_repair_fixture_command('repair_legacy_question_banks.php', $options);
if ($status !== 0 || json_decode($output, true, 512, JSON_THROW_ON_ERROR)['status'] !== 'planned'
        || $before !== local_aiquizgen_repair_fixture_snapshot($course->id)) {
    cli_error('The repair plan must preserve the entire fixture.');
}
$missing = array_replace($options, [1 => '--categoryid=' . PHP_INT_MAX]);
[$status] = local_aiquizgen_repair_fixture_command('repair_legacy_question_banks.php', [...$missing, '--apply']);
if ($status === 0 || $before !== local_aiquizgen_repair_fixture_snapshot($course->id)) {
    cli_error('A missing legacy category must be refused without changes.');
}
$nativebanks = get_fast_modinfo($nativecourseid)->get_instances_of('qbank');
$nativebank = reset($nativebanks);
if (!$nativebank) {
    cli_error('The native fixture must contain its own Question Bank activity.');
}
$crosscourse = array_replace($options, [2 => "--bankcmid=$nativebank->id"]);
[$status] = local_aiquizgen_repair_fixture_command('repair_legacy_question_banks.php', [...$crosscourse, '--apply']);
if ($status === 0 || $before !== local_aiquizgen_repair_fixture_snapshot($course->id)) {
    cli_error('A cross-course destination must be refused without changes.');
}

// Model an orphaned category context in this disposable fixture only.
$DB->set_field('question_categories', 'contextid', 0, ['id' => $category->id]);
try {
    $orphan = local_aiquizgen_repair_fixture_snapshot($course->id);
    [$status] = local_aiquizgen_repair_fixture_command('repair_legacy_question_banks.php', [...$options, '--apply']);
    if ($status === 0 || $orphan !== local_aiquizgen_repair_fixture_snapshot($course->id)) {
        throw new RuntimeException('An orphaned category context must be refused without changes.');
    }
} finally {
    $DB->set_field('question_categories', 'contextid', $source->id, ['id' => $category->id]);
}

foreach (['repaired', 'already_repaired'] as $expected) {
    [$status, $output] = local_aiquizgen_repair_fixture_command('repair_legacy_question_banks.php', [...$options, '--apply']);
    if ($status !== 0 || json_decode($output, true, 512, JSON_THROW_ON_ERROR)['status'] !== $expected) {
        cli_error('The repair must succeed once and recognize repeat execution.');
    }
}
(new \mod_qbank\task\transfer_question_categories())->execute();
$after = local_aiquizgen_repair_fixture_snapshot($course->id);
$moved = $DB->get_record('question_categories', ['id' => $category->id], '*', MUST_EXIST);
if ($after['integrity']['bank_entry_in_non_module_context'] !== 0 || $after['integrity']['bank_entry_without_category'] !== 0
        || $nativebefore !== local_aiquizgen_repair_fixture_snapshot($nativecourseid)
        || (int) $moved->contextid !== $destination->id || (int) $moved->parent !== (int) $top->id
        || $before['inventory']['question_categories']['count'] !== $after['inventory']['question_categories']['count']) {
    cli_error('The repaired category must survive transfer and the native fixture must stay intact.');
}
unset($before['inventory']['question_categories'], $after['inventory']['question_categories']);
if ($before['inventory'] !== $after['inventory']) {
    cli_error('Relocating the category changed other historical records.');
}

foreach ($questionids as $questionid) {
    $file = $storage->get_file($destination->id, 'question', 'questiontext', $questionid, '/', 'fixture.txt');
    $tag = ['component' => 'core_question', 'itemtype' => 'question', 'itemid' => $questionid];
    if (!$file || $file->get_content() !== "Synthetic attachment $questionid"
            || $storage->get_file($source->id, 'question', 'questiontext', $questionid, '/', 'fixture.txt')
            || !$DB->record_exists('tag_instance', $tag + ['contextid' => $destination->id])
            || $DB->record_exists('tag_instance', $tag + ['contextid' => $source->id])) {
        cli_error('An attachment or tag was not correctly relocated for both historical question versions.');
    }
}
cli_writeln('Legacy bank repair fixture passed, including native transfer, dry run and repeat execution.');
