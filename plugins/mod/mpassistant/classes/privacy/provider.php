<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace mod_mpassistant\privacy;

use context;
use context_module;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

use mod_mpassistant\conversation_history;
use mod_mpassistant\usage;

/** Exports and deletes private conversations in their native activity contexts. */
final class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\core_userlist_provider {
    /** @var string Activity relation used for context discovery and scoped export. */
    private const ACTIVITY_JOIN = 'JOIN {mpassistant} a ON a.id = t.assistantid
                                    JOIN {course_modules} cm ON cm.instance = a.id AND cm.course = a.course
                                    JOIN {modules} m ON m.id = cm.module';
    private const TABLES = [conversation_history::TABLE, usage::TABLE];

    #[\Override]
    public static function get_metadata(collection $collection): collection {
        $fields = ['assistantid', 'userid', 'thread', 'question', 'status', 'mode', 'citationsjson', 'answerjson', 'timecreated',
            'feedbackrating', 'feedbackcomment', 'feedbacktime', 'usageid', 'reviewnotice', 'expiresat'];
        $collection->add_database_table(conversation_history::TABLE, array_combine($fields,
            array_map(static fn(string $field): string => 'privacy:metadata:turn:' . $field, $fields)),
            'privacy:metadata:turn');
        $fields = ['courseid', 'assistantid', 'cmid', 'userid', 'ispreview', 'status', 'timecreated',
            'callsjson', 'inputtokens', 'outputtokens', 'unknowncalls'];
        $collection->add_database_table(usage::TABLE, array_combine($fields,
            array_map(static fn(string $field): string => 'privacy:metadata:usage:' . $field, $fields)), 'privacy:metadata:usage');
        return $collection;
    }

    #[\Override]
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contexts = new contextlist();
        foreach (self::TABLES as $table) {
            $contexts->add_from_sql("SELECT DISTINCT ctx.id
                                   FROM {{$table}} t " . self::ACTIVITY_JOIN . "
                                   JOIN {context} ctx ON ctx.instanceid = cm.id
                                  WHERE ctx.contextlevel = :level AND m.name = :module AND t.userid = :userid",
                ['level' => CONTEXT_MODULE, 'module' => 'mpassistant', 'userid' => $userid]);
        }
        return $contexts;
    }

    #[\Override]
    public static function get_users_in_context(userlist $userlist): void {
        $assistantid = self::activity_id($userlist->get_context());
        if (!$assistantid) {
            return;
        }
        foreach (self::TABLES as $table) {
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
            $rows = $DB->get_recordset_sql("SELECT t.id, t.question, t.status, t.mode, t.citationsjson, t.answerjson, t.timecreated,
                                                   t.feedbackrating, t.feedbackcomment, t.feedbacktime, t.reviewnotice, t.expiresat
                                             FROM {{$table}} t " . self::ACTIVITY_JOIN . "
                                            WHERE cm.id = :cmid AND m.name = :module AND t.userid = :userid
                                              AND t.expiresat > :now
                                         ORDER BY t.timecreated ASC, t.id ASC",
                ['cmid' => $context->instanceid, 'module' => 'mpassistant', 'userid' => $contextlist->get_user()->id,
                    'now' => time()]);
            try {
                $index = 0;
                $path = [get_string('conversationhistory', 'mod_mpassistant')];
                foreach ($rows as $turn) {
                    $data = (object) [
                        'question' => $turn->question,
                        'status' => $turn->status,
                        'response' => self::authorized_response($context, $contextlist->get_user(), $turn),
                        'timecreated' => transform::datetime($turn->timecreated),
                        'teacherreviewnotice' => (bool)$turn->reviewnotice,
                        'expiresat' => transform::datetime($turn->expiresat),
                    ];
                    if ($turn->feedbackrating !== null) {
                        $data->feedback = (object) [
                            'rating' => (int)$turn->feedbackrating === 1 ? 'helpful' : 'unhelpful',
                            'comment' => $turn->feedbackcomment,
                            'time' => transform::datetime($turn->feedbacktime),
                        ];
                    }
                    writer::with_context($context)->export_data([...$path, (string) ++$index], $data);
                }
            } finally {
                $rows->close();
            }
            self::export_usage($context, $contextlist->get_user()->id);
        }
    }

    private static function export_usage(context_module $context, int $userid): void {
        global $DB;
        $table = usage::TABLE;
        $rows = $DB->get_recordset_select($table, 'cmid = ? AND userid = ? AND timecreated > ?',
            [$context->instanceid, $userid, usage::cutoff()], 'timecreated, id',
            'id, ispreview, status, timecreated, callsjson, inputtokens, outputtokens, unknowncalls');
        try {
            $path = get_string('usagehistory', 'mod_mpassistant');
            foreach ($rows as $record) {
                $record->timecreated = transform::datetime($record->timecreated);
                $record->calls = $record->callsjson === null ? null : json_decode($record->callsjson);
                unset($record->callsjson);
                writer::with_context($context)->export_data([$path, (string)$record->id], $record);
            }
        } finally {
            $rows->close();
        }
    }

    #[\Override]
    public static function delete_data_for_all_users_in_context(context $context): void {
        global $DB;

        $assistantid = self::activity_id($context);
        if ($assistantid) {
            foreach (self::TABLES as $table) {
                $DB->delete_records($table, ['assistantid' => $assistantid]);
            }
        }
    }

    #[\Override]
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        global $DB;

        foreach ($contextlist as $context) {
            $assistantid = self::activity_id($context);
            if ($assistantid) {
                foreach (self::TABLES as $table) {
                    $DB->delete_records($table, ['assistantid' => $assistantid, 'userid' => $contextlist->get_user()->id]);
                }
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
                foreach (self::TABLES as $table) {
                    $DB->delete_records_select($table, "assistantid = :assistantid AND userid $in", $params + ['assistantid' => $assistantid]);
                }
            }
        }
    }

    /** Apply the owner's current activity and evidence authority to generated text in an export. */
    private static function authorized_response(context_module $context, \stdClass $owner, \stdClass $turn): array {
        global $USER;
        if (empty($turn->answerjson)) {
            return [];
        }
        if ($owner->id != $USER->id) {
            return [];
        }
        $access = \mod_mpassistant\activity::refresh_view($context->instanceid);
        if (!$access || \mod_mpassistant\assistant::blocked($access)) {
            return [];
        }
        try {
            $scope = \mod_mpassistant\assistant::resolve($access['instance']);
            $response = conversation_history::replay($turn, $scope);
            return $response ? ['answer' => $response['answer']] : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return int Assistant instance ID for an approved native activity context, or zero. */
    private static function activity_id(context $context): int {
        if (!$context instanceof context_module) {
            return 0;
        }
        $cm = get_coursemodule_from_id('mpassistant', $context->instanceid);
        return $cm ? (int) $cm->instance : 0;
    }
}
