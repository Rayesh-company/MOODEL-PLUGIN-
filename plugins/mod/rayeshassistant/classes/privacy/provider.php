<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace mod_rayeshassistant\privacy;

use context;
use context_module;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_rayeshassistant\answer_output;
use mod_rayeshassistant\conversation_history;

/** Exports and deletes private conversations in their native activity contexts. */
final class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\core_userlist_provider {
    /** @var string Activity relation used for context discovery and scoped export. */
    private const ACTIVITY_JOIN = 'JOIN {rayeshassistant} a ON a.id = t.assistantid
                                    JOIN {course_modules} cm ON cm.instance = a.id AND cm.course = a.course
                                    JOIN {modules} m ON m.id = cm.module';

    #[\Override]
    public static function get_metadata(collection $collection): collection {
        $fields = ['assistantid', 'userid', 'question', 'status', 'mode', 'citationsjson', 'answerjson', 'timecreated'];
        $collection->add_database_table(conversation_history::TABLE, array_combine($fields,
            array_map(static fn(string $field): string => 'privacy:metadata:turn:' . $field, $fields)),
            'privacy:metadata:turn');
        return $collection;
    }

    #[\Override]
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contexts = new contextlist();
        $table = conversation_history::TABLE;
        $contexts->add_from_sql("SELECT DISTINCT ctx.id
                                   FROM {{$table}} t " . self::ACTIVITY_JOIN . "
                                   JOIN {context} ctx ON ctx.instanceid = cm.id
                                  WHERE ctx.contextlevel = :level AND m.name = :module AND t.userid = :userid",
            ['level' => CONTEXT_MODULE, 'module' => 'rayeshassistant', 'userid' => $userid]);
        return $contexts;
    }

    #[\Override]
    public static function get_users_in_context(userlist $userlist): void {
        $assistantid = self::activity_id($userlist->get_context());
        if ($assistantid) {
            $table = conversation_history::TABLE;
            $userlist->add_from_sql('userid', "SELECT DISTINCT userid FROM {{$table}} WHERE assistantid = :assistantid",
                ['assistantid' => $assistantid]);
        }
    }

    #[\Override]
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;

        foreach ($contextlist as $context) {
            if (!$context instanceof context_module) {
                continue;
            }
            $table = conversation_history::TABLE;
            $rows = $DB->get_recordset_sql("SELECT t.id, t.question, t.status, t.mode, t.citationsjson, t.answerjson, t.timecreated
                                             FROM {{$table}} t " . self::ACTIVITY_JOIN . "
                                            WHERE cm.id = :cmid AND m.name = :module AND t.userid = :userid
                                              AND a.retentiondays > 0 AND t.timecreated > :now - a.retentiondays * :daylength
                                         ORDER BY t.timecreated ASC, t.id ASC",
                ['cmid' => $context->instanceid, 'module' => 'rayeshassistant', 'userid' => $contextlist->get_user()->id,
                    'now' => time(), 'daylength' => DAYSECS]);
            try {
                $index = 0;
                $path = [get_string('conversationhistory', 'mod_rayeshassistant')];
                foreach ($rows as $turn) {
                    $data = (object) [
                        'question' => $turn->question,
                        'status' => $turn->status,
                        'response' => self::authorized_response($context, $contextlist->get_user(), $turn),
                        'timecreated' => transform::datetime($turn->timecreated),
                    ];
                    writer::with_context($context)->export_data([...$path, (string) ++$index], $data);
                }
            } finally {
                $rows->close();
            }
        }
    }

    #[\Override]
    public static function delete_data_for_all_users_in_context(context $context): void {
        global $DB;

        $assistantid = self::activity_id($context);
        if ($assistantid) {
            $DB->delete_records(conversation_history::TABLE, ['assistantid' => $assistantid]);
        }
    }

    #[\Override]
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        global $DB;

        foreach ($contextlist as $context) {
            $assistantid = self::activity_id($context);
            if ($assistantid) {
                $DB->delete_records(conversation_history::TABLE,
                    ['assistantid' => $assistantid, 'userid' => $contextlist->get_user()->id]);
            }
        }
    }

    #[\Override]
    public static function delete_data_for_users(approved_userlist $userlist): void {
        global $DB;

        $assistantid = self::activity_id($userlist->get_context());
        if ($assistantid) {
            foreach (array_chunk($userlist->get_userids(), 500) as $users) {
                [$in, $params] = $DB->get_in_or_equal($users, SQL_PARAMS_NAMED, 'actor');
                $DB->delete_records_select(conversation_history::TABLE, "assistantid = :assistantid AND userid $in",
                    $params + ['assistantid' => $assistantid]);
            }
        }
    }

    /** Apply the owner's current activity and evidence authority to generated text in an export. */
    private static function authorized_response(context_module $context, \stdClass $owner, \stdClass $turn): array {
        global $USER;
        if (empty($turn->answerjson)) {
            return [];
        }
        $original = $USER;
        try {
            \core\session\manager::set_user($owner);
            $access = \mod_rayeshassistant\activity::refresh_view((int) $context->instanceid);
            if (!$access || \mod_rayeshassistant\assessment_policy::blocks((int) $access['course']->id)) {
                return [];
            }
            $anchors = json_decode($turn->citationsjson, true, flags: JSON_THROW_ON_ERROR);
            $scope = \mod_rayeshassistant\activity::publication_ids((int) $access['instance']->id);
            $verified = \local_rayeshcore\course_knowledge::reauthorize_history(
                (int) $access['course']->id, [$anchors], $scope,
            )[0] ?? [];
            if (count($anchors) !== count($verified) || ($turn->status === 'grounded' && !$verified)) {
                return [];
            }
            $saved = json_decode($turn->answerjson, true, flags: JSON_THROW_ON_ERROR);
            $response = is_array($saved) ? array_intersect_key($saved, array_flip(['answer', 'general'])) : [];
            $clarification = answer_output::clarification_text($saved['clarification'] ?? null);
            if ($clarification !== '') {
                $response['clarification'] = $clarification;
            }
            return $response;
        } catch (\moodle_exception | \JsonException) {
            return [];
        } finally {
            \core\session\manager::set_user($original);
            reload_all_capabilities();
        }
    }

    /** @return int Assistant instance ID for an approved native activity context, or zero. */
    private static function activity_id(context $context): int {
        if (!$context instanceof context_module) {
            return 0;
        }
        $cm = get_coursemodule_from_id('rayeshassistant', $context->instanceid);
        return $cm ? (int) $cm->instance : 0;
    }
}
