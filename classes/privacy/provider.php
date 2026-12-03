<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_aiquizgen\privacy;

use context;
use context_course;
use core\lock\lock_config;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_aiquizgen\legacy_workflow;

/** Course-scoped privacy operations for legacy quiz authoring data. */
final class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\core_userlist_provider {
    #[\Override]
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('local_aiquizgen_sessions', [
            'userid' => 'privacy:metadata:actor',
            'prompt' => 'privacy:metadata:prompt',
            'difficulty' => 'privacy:metadata:configuration',
            'qtypes' => 'privacy:metadata:configuration',
            'targetqcount' => 'privacy:metadata:configuration',
            'status' => 'privacy:metadata:status',
            'quizid' => 'privacy:metadata:quiz',
            'timecreated' => 'privacy:metadata:time',
            'timemodified' => 'privacy:metadata:time',
        ], 'privacy:metadata:sessions');
        $collection->add_database_table('local_aiquizgen_questions', [
            'sessionid' => 'privacy:metadata:sessionid',
            'questiontext' => 'privacy:metadata:question',
            'questiondata' => 'privacy:metadata:question',
            'editedbyuser' => 'privacy:metadata:configuration',
            'repromptcount' => 'privacy:metadata:configuration',
            'moodlequestionid' => 'privacy:metadata:questionid',
        ], 'privacy:metadata:questions');
        $collection->add_external_location_link('legacy_quiz_provider', [
            'prompt' => 'privacy:metadata:prompt',
            'sources' => 'privacy:metadata:sources',
            'context' => 'privacy:metadata:providercontext',
        ], 'privacy:metadata:provider');
        return $collection;
    }

    #[\Override]
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contexts = new contextlist();
        $contexts->add_from_sql(
            'SELECT c.id
               FROM {context} c
               JOIN {local_aiquizgen_sessions} s ON s.courseid = c.instanceid
              WHERE c.contextlevel = :level AND s.userid = :userid',
            ['level' => CONTEXT_COURSE, 'userid' => $userid],
        );
        return $contexts;
    }

    #[\Override]
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context instanceof context_course) {
            $userlist->add_from_sql('userid', 'SELECT userid FROM {local_aiquizgen_sessions} WHERE courseid = :courseid', [
                'courseid' => $context->instanceid,
            ]);
        }
    }

    #[\Override]
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;

        foreach ($contextlist as $context) {
            if (!$context instanceof context_course) {
                continue;
            }
            $sessions = $DB->get_recordset('local_aiquizgen_sessions', [
                'courseid' => $context->instanceid,
                'userid' => $contextlist->get_user()->id,
            ], 'id', 'id, prompt, difficulty, qtypes, targetqcount, status, quizid, timecreated, timemodified');
            try {
                foreach ($sessions as $session) {
                    $session->timecreated = transform::datetime($session->timecreated);
                    $session->timemodified = transform::datetime($session->timemodified);
                    $path = [get_string('pluginname', 'local_aiquizgen'), (string) $session->id];
                    writer::with_context($context)->export_data($path, $session);
                    $questions = $DB->get_recordset('local_aiquizgen_questions', ['sessionid' => $session->id], 'id',
                        'id, qtype, questiontext, questiondata, editedbyuser, repromptcount, moodlequestionid');
                    try {
                        foreach ($questions as $question) {
                            writer::with_context($context)->export_data([...$path, 'questions', (string) $question->id], $question);
                        }
                    } finally {
                        $questions->close();
                    }
                }
            } finally {
                $sessions->close();
            }
        }
    }

    #[\Override]
    public static function delete_data_for_all_users_in_context(context $context): void {
        if ($context instanceof context_course) {
            self::erase((int) $context->instanceid, null);
        }
    }

    #[\Override]
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        foreach ($contextlist as $context) {
            if ($context instanceof context_course) {
                self::erase((int) $context->instanceid, [(int) $contextlist->get_user()->id]);
            }
        }
    }

    #[\Override]
    public static function delete_data_for_users(approved_userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context instanceof context_course && $userlist->get_userids()) {
            self::erase((int) $context->instanceid, $userlist->get_userids());
        }
    }

    /**
     * Remove legacy session copies, serialized with Core's optional migration task.
     *
     * @param int $courseid approved course
     * @param int[]|null $userids approved users or all users in the course
     */
    private static function erase(int $courseid, ?array $userids): void {
        global $DB;

        $lock = lock_config::get_lock_factory('local_rayeshcore_import')->get_lock('legacy_quiz', 10);
        if (!$lock) {
            throw new \moodle_exception('privacy:busy', 'local_aiquizgen');
        }
        try {
            legacy_workflow::write_sessions($courseid, static function () use ($DB, $courseid, $userids): void {
                $params = ['courseid' => $courseid];
                $select = 'courseid = :courseid';
                if ($userids !== null) {
                    [$condition, $users] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'actor');
                    $select .= " AND userid $condition";
                    $params += $users;
                }
                $DB->delete_records_select('local_aiquizgen_questions',
                    "sessionid IN (SELECT id FROM {local_aiquizgen_sessions} WHERE $select)", $params);
                $DB->delete_records_select('local_aiquizgen_sessions', $select, $params);
            });
        } finally {
            $lock->release();
        }
    }
}
