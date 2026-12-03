<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use core\lock\lock_config;
use core_text;
use moodle_exception;
use stdClass;

/** Additive import of valid links from completed legacy Rayesh quiz sessions. */
final class legacy_quiz_import {
    /** @var int Limit import work in each scheduled run. */
    private const BATCH_SIZE = 100;

    /**
     * Import verified native quiz links, skipping rows already imported.
     *
     * @internal For scheduled migration while the legacy quiz route is being retired.
     */
    public static function run(): void {
        global $DB;

        $manager = $DB->get_manager();
        foreach (['local_aiquizgen_sessions', 'local_aiquizgen_questions', 'quiz', 'quiz_slots'] as $table) {
            if (!$manager->table_exists($table)) {
                return;
            }
        }

        $lock = lock_config::get_lock_factory('local_rayeshcore_import')->get_lock('legacy_quiz', 10);
        if (!$lock) {
            throw new moodle_exception('artifactbusy', 'local_rayeshcore');
        }

        try {
            $sessions = $DB->get_recordset_sql(
                'SELECT s.id, s.courseid, s.userid, s.timecreated, s.timemodified, q.id AS quizid, q.name, cm.id AS cmid
                   FROM {local_aiquizgen_sessions} s
                   JOIN {course} c ON c.id = s.courseid
                   JOIN {user} u ON u.id = s.userid
                   JOIN {quiz} q ON q.id = s.quizid AND q.course = s.courseid
                   JOIN {course_modules} cm ON cm.instance = q.id AND cm.course = q.course AND cm.deletioninprogress = 0
                   JOIN {modules} m ON m.id = cm.module AND m.name = :modulename
              LEFT JOIN {local_rayeshcore_artifacts} a ON a.legacysessionid = s.id
                  WHERE s.status = :status AND a.id IS NULL
               ORDER BY s.id',
                ['modulename' => 'quiz', 'status' => 'published'],
                0,
                self::BATCH_SIZE,
            );
            try {
                foreach ($sessions as $session) {
                    self::import_session($session);
                }
            } finally {
                $sessions->close();
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Record one historical quiz and its verified bank entry links in a transaction.
     *
     * @param stdClass $session verified legacy and native identity
     */
    private static function import_session(stdClass $session): void {
        global $DB;

        $questions = $DB->get_records_sql(
            'SELECT l.id AS legacy_question_id, v.questionid AS native_question_id,
                    v.questionbankentryid AS native_question_bank_entry_id, v.version AS native_question_version
               FROM {local_aiquizgen_questions} l
               JOIN {question_versions} v ON v.questionid = l.moodlequestionid
               JOIN {question_bank_entries} b ON b.id = v.questionbankentryid
               JOIN {question} q ON q.id = v.questionid
              WHERE l.sessionid = :sessionid
                AND EXISTS (
                    SELECT 1
                      FROM {question_references} r
                      JOIN {quiz_slots} slot ON slot.id = r.itemid
                      JOIN {context} ctx ON ctx.id = r.usingcontextid
                     WHERE r.questionbankentryid = b.id AND r.component = :component AND r.questionarea = :area
                       AND slot.quizid = :quizid AND ctx.contextlevel = :contextlevel AND ctx.instanceid = :cmid
                )
           ORDER BY l.id',
            [
                'sessionid' => $session->id,
                'component' => 'mod_quiz',
                'area' => 'slot',
                'quizid' => $session->quizid,
                'contextlevel' => CONTEXT_MODULE,
                'cmid' => $session->cmid,
            ],
        );
        $questions = array_values(array_map(
            static fn(stdClass $question): array => array_map('intval', (array) $question),
            $questions,
        ));

        $transaction = $DB->start_delegated_transaction();
        $title = core_text::substr($session->name, 0, 255);
        $packageid = $DB->insert_record('local_rayeshcore_packages', (object) [
            'courseid' => $session->courseid,
            'name' => $title,
            'createdby' => $session->userid,
            'timecreated' => $session->timecreated,
        ]);
        $artifactid = $DB->insert_record('local_rayeshcore_artifacts', (object) [
            'packageid' => $packageid,
            'kind' => 'quiz',
            'title' => $title,
            'createdby' => $session->userid,
            'timecreated' => $session->timecreated,
            'legacysessionid' => $session->id,
        ]);
        $revision = artifact_registry::revision_record(
            $artifactid,
            1,
            ['legacy_session_id' => (int) $session->id, 'questions' => $questions],
            [],
            artifact_registry::LEGACY_PROVENANCE,
            (int) $session->userid,
            (int) $session->timecreated,
        );
        $revisionid = $DB->insert_record('local_rayeshcore_artifact_revs', $revision);
        $DB->insert_record('local_rayeshcore_publications', (object) [
            'revisionid' => $revisionid,
            'receiptkey' => hash('sha256', 'legacy_quiz_session:' . $session->id),
            'component' => 'mod_quiz',
            'nativecmid' => $session->cmid,
            'nativeinstanceid' => $session->quizid,
            'status' => artifact_registry::LEGACY_PROVENANCE,
            'timecreated' => $session->timecreated,
            'timemodified' => $session->timemodified,
        ]);
        $transaction->allow_commit();
    }
}
