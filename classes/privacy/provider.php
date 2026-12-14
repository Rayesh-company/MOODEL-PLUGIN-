<?php
// This file is part of Moodle - https://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_aiquizgen\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_aiquizgen\moodle_plus_quiz_review;

/** Privacy operations for solution disclosure records. */
final class provider implements \core_privacy\local\metadata\provider, \core_privacy\local\request\plugin\provider,
        \core_privacy\local\request\core_userlist_provider {
    private const TABLE = moodle_plus_quiz_review::TABLE;

    public static function get_metadata(collection $collection): collection {
        $fields = ['cmid', 'userid', 'attemptid', 'timecreated', 'approval'];
        $collection->add_database_table(self::TABLE,
            array_combine($fields, array_map(static fn(string $field): string => 'privacy:metadata:solution:' . $field, $fields)),
            'privacy:metadata:solution');
        return $collection;
    }

    public static function get_contexts_for_userid(int $userid): contextlist {
        $list = new contextlist();
        $list->add_from_sql('SELECT c.id FROM {context} c JOIN {' . self::TABLE . '} s ON s.cmid = c.instanceid
            WHERE c.contextlevel = ? AND s.userid = ?', [CONTEXT_MODULE, $userid]);
        return $list;
    }

    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context instanceof \context_module) {
            $userlist->add_from_sql('userid', 'SELECT userid FROM {' . self::TABLE . '} WHERE cmid = ?', [$context->instanceid]);
        }
    }

    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_module && ($row = $DB->get_record(self::TABLE,
                    ['cmid' => $context->instanceid, 'userid' => $contextlist->get_user()->id]))) {
                writer::with_context($context)->export_data([get_string('privacy:metadata:solution', 'local_aiquizgen')], (object)[
                    'attemptid' => $row->attemptid, 'timecreated' => \core_privacy\local\request\transform::datetime($row->timecreated),
                    'approved' => $row->approval !== '',
                ]);
            }
        }
    }

    public static function delete_data_for_all_users_in_context(\context $context): void {
        global $DB;
        if ($context instanceof \context_module) {
            $DB->delete_records(self::TABLE, ['cmid' => $context->instanceid]);
        }
    }

    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        global $DB;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_module) {
                $DB->delete_records(self::TABLE, ['cmid' => $context->instanceid, 'userid' => $contextlist->get_user()->id]);
            }
        }
    }

    public static function delete_data_for_users(approved_userlist $userlist): void {
        global $DB;
        $context = $userlist->get_context();
        if ($context instanceof \context_module && $userlist->get_userids()) {
            [$sql, $params] = $DB->get_in_or_equal($userlist->get_userids());
            $DB->delete_records_select(self::TABLE, "cmid = ? AND userid $sql", [$context->instanceid, ...$params]);
        }
    }
}
