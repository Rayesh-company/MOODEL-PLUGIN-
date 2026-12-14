<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_rayeshassistant\answer;
use mod_rayeshassistant\conversation_history;
use mod_rayeshassistant\privacy\provider;
use mod_rayeshassistant\task\purge_history;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/modlib.php');

if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    throw new RuntimeException('Run this fixture only in the isolated Moodle environment.');
}

$assert = static function (bool $valid, string $message): void {
    if (!$valid) {
        throw new RuntimeException($message);
    }
};
$generator = \core\test\testing_util::get_data_generator();
\core\session\manager::set_user(get_admin());
$course = $generator->create_course(['shortname' => 'assistant-privacy-' . bin2hex(random_bytes(6))]);
$firstuser = $generator->create_user();
$seconduser = $generator->create_user();
$component = 'mod_rayeshassistant';
$table = conversation_history::TABLE;
$CFG->forced_plugin_settings['tool_recyclebin']['coursebinenable'] = 0;

try {
    $generator->enrol_user($firstuser->id, $course->id, 'student');
    $generator->enrol_user($seconduser->id, $course->id, 'student');
    $module = $DB->get_field('modules', 'id', ['name' => 'rayeshassistant'], MUST_EXIST);
    $create = static fn(string $name, int $retentiondays = 7): stdClass => add_moduleinfo((object) [
        'course' => $course->id, 'section' => 1, 'modulename' => 'rayeshassistant', 'module' => $module,
        'name' => $name, 'visible' => 1, 'visibleoncoursepage' => 1, 'retentiondays' => $retentiondays,
    ], $course);
    $activity = $create('Private synthetic Assistant');
    $other = $create('Separate synthetic Assistant');
    $context = context_module::instance($activity->coursemodule);
    $othercontext = context_module::instance($other->coursemodule);
    $coursecontext = context_course::instance($course->id);
    $turn = static fn(int $instance, int $user, string $label, int $age = 0): int => (int) $DB->insert_record($table, (object) [
        'assistantid' => $instance, 'userid' => $user, 'question' => $label, 'status' => 'grounded', 'mode' => 'explain',
        'citationsjson' => '[{"publicationId":"retired-anchor-for-fixture"}]',
        'answerjson' => '{"answer":"Synthetic response from the unavailable publication"}', 'timecreated' => time() - $age,
    ]);
    $own = $turn($activity->instance, $firstuser->id, 'Own private question');
    $otheruser = $turn($activity->instance, $seconduser->id, 'Another person’s question');
    $otherinstance = $turn($other->instance, $firstuser->id, 'Different activity question');
    $expired = $turn($activity->instance, $firstuser->id, 'Expired question', 8 * DAYSECS);

    $expectedcontexts = [(int) $context->id, (int) $othercontext->id];
    $contexts = array_map('intval', provider::get_contexts_for_userid($firstuser->id)->get_contextids());
    $assert(!array_diff($expectedcontexts, $contexts) && count($contexts) === 2, 'The privacy provider missed a native context.');
    $users = new userlist($context, $component);
    provider::get_users_in_context($users);
    $assert(!array_diff([(int) $firstuser->id, (int) $seconduser->id], array_map('intval', $users->get_userids()))
        && count($users->get_userids()) === 2, 'The activity user list missed or added an owner.');

    $approved = new approved_contextlist($firstuser, $component, [$context->id, $coursecontext->id]);
    $PAGE->set_context(context_system::instance());
    writer::reset();
    provider::export_user_data($approved);
    $export = writer::with_context($context)->finalise_content();
    $archive = new ZipArchive();
    $assert($archive->open($export) === true, 'Moodle did not create an export archive.');
    $data = [];
    for ($index = 0; $index < $archive->numFiles; $index++) {
        if (str_ends_with($archive->getNameIndex($index), '/data.json')) {
            $data[] = json_decode($archive->getFromIndex($index), true, flags: JSON_THROW_ON_ERROR);
        }
    }
    $archive->close();
    $assert(count($data) === 1 && array_keys($data[0]) === ['question', 'status', 'response', 'timecreated']
        && $data[0]['question'] === 'Own private question' && $data[0]['status'] === 'grounded' && $data[0]['response'] === [],
        'The export included expired data, another context or owner, or a private citation.');

    $disabled = $create('Assistant without retention', 0);
    $longer = $create('Assistant with 30-day retention', 30);
    $disabledlegacy = $turn($disabled->instance, $firstuser->id, 'Owned legacy row at zero days', DAYSECS);
    $recent7 = $turn($activity->instance, $firstuser->id, 'Owned turn aged six days', 6 * DAYSECS);
    $retained30 = $turn($longer->instance, $firstuser->id, 'Owned turn aged 29 days', 29 * DAYSECS);
    $expired30 = $turn($longer->instance, $firstuser->id, 'Owned turn aged 31 days', 31 * DAYSECS);
    $peer30 = $turn($longer->instance, $seconduser->id, 'Peer turn aged 29 days', 29 * DAYSECS);
    \core\session\manager::set_user($firstuser);
    try {
        $disabledid = (int) $disabled->coursemodule;
        $newdisabledquestion = 'Owned new turn with retention disabled';
        conversation_history::remember($disabledid, $newdisabledquestion, answer::outcome('abstain', 'explain'));
        $assert(conversation_history::read($disabledid) === []
            && !$DB->record_exists($table, ['assistantid' => $disabled->instance, 'userid' => $firstuser->id,
                'question' => $newdisabledquestion]), 'Zero-day retention retained a new turn or displayed a legacy row.');
        $assert(array_column(conversation_history::read((int) $activity->coursemodule), 'question')
            === ['Own private question', 'Owned turn aged six days'], 'Seven-day retention mishandled an owned or peer turn.');
        $assert(array_column(conversation_history::read((int) $longer->coursemodule), 'question')
            === ['Owned turn aged 29 days'], 'Thirty-day retention exposed a peer or expired turn, or omitted the current turn.');
        \core\session\manager::set_user($seconduser);
        $assert(array_column(conversation_history::read((int) $longer->coursemodule), 'question')
            === ['Peer turn aged 29 days'], 'The second learner did not see only their own retained turn.');
    } finally {
        \core\session\manager::set_user(get_admin());
    }

    $task = \core\task\manager::get_scheduled_task(purge_history::class);
    $assert($task instanceof purge_history, 'Moodle did not register the scheduled retention task.');
    $exists = static fn(int $id): bool => $DB->record_exists($table, ['id' => $id]);
    // The scheduled task scans the entire fixture site. Roll back its changes after asserting the native result.
    $transaction = $DB->start_delegated_transaction();
    $rollback = new RuntimeException('Roll back the scheduled retention fixture.');
    try {
        $newestexpired = $DB->get_field($table, 'timecreated', ['id' => $disabledlegacy], MUST_EXIST);
        $assert($DB->count_records_select($table, 'timecreated <= ?', [$newestexpired]) <= 250,
            'The fixture rows are outside one scheduled retention batch. Use a fresh isolated fixture.');
        $task->execute();
        $assert(!$exists($disabledlegacy), 'The scheduled task kept a row with retention disabled.');
        $assert(!$exists($expired) && $exists($own) && $exists($recent7) && $exists($otheruser),
            'Seven-day retention removed current data or kept an expired turn.');
        $assert(!$exists($expired30) && $exists($retained30) && $exists($peer30),
            'Thirty-day retention removed current data or kept an expired turn.');
    } catch (Throwable $failure) {
        $transaction->rollback($failure);
    }
    try {
        $transaction->rollback($rollback);
    } catch (RuntimeException $failure) {
        if ($failure !== $rollback) {
            throw $failure;
        }
    }
    $assert($exists($disabledlegacy) && $exists($expired) && $exists($expired30),
        'The scheduled task changes were not rolled back.');

    provider::delete_data_for_user($approved);
    $assert(!$exists($own) && !$exists($recent7) && !$exists($expired) && $exists($otheruser) && $exists($otherinstance)
        && $exists($retained30), 'Single-user deletion crossed activity or user bounds.');
    provider::delete_data_for_users(new approved_userlist($context, $component, [$seconduser->id]));
    $assert(!$exists($otheruser) && $exists($otherinstance), 'Bulk deletion crossed activity bounds or missed its user.');
    provider::delete_data_for_all_users_in_context($coursecontext);
    $assert($exists($otherinstance), 'A course context deleted an unrelated activity turn.');
    provider::delete_data_for_all_users_in_context($othercontext);
    $assert(!$exists($otherinstance), 'Activity deletion did not erase its private conversation turns.');

} finally {
    writer::reset();
    delete_course($course, false);
    delete_user($firstuser);
    delete_user($seconduser);
}
$assert(!$DB->record_exists('course', ['id' => $course->id])
    && !$DB->record_exists('user', ['id' => $firstuser->id, 'deleted' => 0])
    && !$DB->record_exists('user', ['id' => $seconduser->id, 'deleted' => 0])
    && !$DB->record_exists_select($table, 'userid = ? OR userid = ?', [$firstuser->id, $seconduser->id]),
    'The fixture left its course, active user accounts, or private conversation rows.');
echo "Moodle export, single and bulk erasure, native context isolation, and scheduled Assistant retention verified for 0, 7 and 30 days.\n";
echo "The scheduled purge rolled back and isolated fixture data cleanup was verified.\n";
