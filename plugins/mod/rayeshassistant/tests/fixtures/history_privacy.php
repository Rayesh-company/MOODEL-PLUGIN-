<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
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
    $module = $DB->get_field('modules', 'id', ['name' => 'rayeshassistant'], MUST_EXIST);
    $create = static fn(string $name): stdClass => add_moduleinfo((object) [
        'course' => $course->id, 'section' => 1, 'modulename' => 'rayeshassistant', 'module' => $module,
        'name' => $name, 'visible' => 1, 'visibleoncoursepage' => 1, 'retentiondays' => 7,
    ], $course);
    $activity = $create('Private synthetic Assistant');
    $other = $create('Separate synthetic Assistant');
    $context = context_module::instance($activity->coursemodule);
    $othercontext = context_module::instance($other->coursemodule);
    $coursecontext = context_course::instance($course->id);
    $turn = static fn(int $instance, int $user, string $label, int $age = 0): int => (int) $DB->insert_record($table, (object) [
        'assistantid' => $instance, 'userid' => $user, 'question' => $label, 'status' => 'grounded', 'mode' => 'explain',
        'citationsjson' => '[{"publicationId":"retired-anchor-for-fixture"}]', 'timecreated' => time() - $age,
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
    $assert(count($data) === 1 && array_keys($data[0]) === ['question', 'status', 'timecreated']
        && $data[0]['question'] === 'Own private question' && $data[0]['status'] === 'grounded',
        'The export included expired data, another context or owner, or a private citation.');

    $task = \core\task\manager::get_scheduled_task(purge_history::class);
    $assert($task instanceof purge_history, 'Moodle did not register the scheduled retention task.');
    $task->execute();
    $exists = static fn(int $id): bool => $DB->record_exists($table, ['id' => $id]);
    $assert(!$exists($expired) && $exists($own) && $exists($otheruser), 'Retention removed current data or kept an expired turn.');

    provider::delete_data_for_user($approved);
    $assert(!$exists($own) && $exists($otheruser) && $exists($otherinstance), 'Single-user deletion crossed activity or user bounds.');
    provider::delete_data_for_users(new approved_userlist($context, $component, [$seconduser->id]));
    $assert(!$exists($otheruser) && $exists($otherinstance), 'Bulk deletion crossed activity bounds or missed its user.');
    provider::delete_data_for_all_users_in_context($coursecontext);
    $assert($exists($otherinstance), 'A course context deleted an unrelated activity turn.');
    provider::delete_data_for_all_users_in_context($othercontext);
    $assert(!$exists($otherinstance), 'Activity deletion did not erase its private conversation turns.');

    echo "Moodle export, single and bulk erasure, native context isolation, and scheduled Assistant retention verified.\n";
} finally {
    writer::reset();
    delete_course($course, false);
    delete_user($firstuser);
    delete_user($seconduser);
}
