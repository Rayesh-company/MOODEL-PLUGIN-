<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_aiquizgen;

use core\lock\lock_config;
use local_rayeshcore\release_authorization;
use local_rayeshcore\source_lifecycle;
use mod_quiz\quiz_settings;
use moodle_exception;
use question_bank;
use stdClass;

/** Publishes a server-owned, approved revision through Moodle Quiz and Question Bank. */
final class quiz_publication {
    /**
     * Retire a staged quiz during approved privacy erasure while the caller owns the Artifact lock.
     *
     * @param int $courseid exact receipt course
     * @param stdClass $receipt hidden Publication receipt
     * @return string receipt state after inspection and any native removal
     */
    public static function retire_for_privacy(int $courseid, stdClass $receipt): string {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->libdir . '/questionlib.php');
        if ($receipt->status !== 'publishing_hidden' || $receipt->component !== 'mod_quiz') {
            return $receipt->status;
        }
        try {
            $module = self::native_module($courseid, $receipt);
        } catch (moodle_exception) {
            return 'privacy_quarantined';
        }
        $graded = $DB->record_exists_sql('SELECT 1 FROM {grade_items} i JOIN {grade_grades} g ON g.itemid = i.id
            WHERE i.courseid = :courseid AND i.itemtype = :itemtype AND i.itemmodule = :itemmodule AND i.iteminstance = :quiz', [
                'courseid' => $courseid, 'itemtype' => 'mod', 'itemmodule' => 'quiz', 'quiz' => $module->instance,
            ]);
        if ($module->visible || $graded || $DB->record_exists('quiz_attempts', ['quiz' => $module->instance])
                || $DB->record_exists('quiz_grades', ['quiz' => $module->instance])) {
            return 'privacy_preserved';
        }
        try {
            self::verify_snapshot($courseid, $receipt);
        } catch (moodle_exception) {
            return 'privacy_quarantined';
        }
        if (class_exists(\tool_recyclebin\course_bin::class) && \tool_recyclebin\course_bin::is_enabled()) {
            return 'privacy_quarantined';
        }

        $contextid = \context_module::instance($module->id)->id;
        $references = $DB->get_records_sql('SELECT r.id, r.questionbankentryid, v.questionid, c.contextid
              FROM {question_references} r
              JOIN {question_versions} v ON v.questionbankentryid = r.questionbankentryid AND v.version = r.version
              JOIN {question_bank_entries} e ON e.id = r.questionbankentryid
              JOIN {question_categories} c ON c.id = e.questioncategoryid
             WHERE r.usingcontextid = :context AND r.component = :component AND r.questionarea = :area', [
                'context' => $contextid, 'component' => 'mod_quiz', 'area' => 'slot',
            ]);
        if (!$references || count($references) !== $DB->count_records('quiz_slots', ['quizid' => $module->instance])) {
            return 'privacy_quarantined';
        }
        foreach ($references as $reference) {
            $entry = ['questionbankentryid' => $reference->questionbankentryid];
            if ($DB->count_records('question_references', $entry) !== 1 || $DB->count_records('question_versions', $entry) !== 1
                    || $DB->record_exists('question_set_references', ['questionscontextid' => $reference->contextid])
                    || \question_engine::questions_in_use([(int) $reference->questionid])) {
                return 'privacy_quarantined';
            }
        }
        \core_courseformat\formatactions::cm($courseid)->delete((int) $module->id);
        foreach ($references as $reference) {
            question_delete_question((int) $reference->questionid);
        }
        foreach ($references as $reference) {
            if ($DB->record_exists('question', ['id' => $reference->questionid])) {
                return 'privacy_quarantined';
            }
        }
        if ($DB->record_exists('course_modules', ['id' => $module->id])
                || $DB->record_exists('quiz', ['id' => $module->instance, 'course' => $courseid])) {
            return 'privacy_quarantined';
        }
        return 'privacy_erased';
    }

    /**
     * Creates or resumes a publication for the exact authorized release.
     *
     * @param int $courseid native course ID
     * @param int $authorizationid persisted Release Authorization
     * @param bool $activate whether to show the completed native object after validation
     * @return stdClass publication receipt
     */
    public static function publish(int $courseid, int $authorizationid, bool $activate = true): stdClass {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/course/lib.php');
        $release = release_authorization::for_publication($courseid, $authorizationid);
        $authorization = $release['authorization'];
        $key = hash('sha256', 'approved-quiz:' . $authorization->approvalid . ':' . $authorization->settingshash);
        $lock = lock_config::get_lock_factory('local_aiquizgen_publication')->get_lock($key, 10);
        if (!$lock) {
            throw new moodle_exception('quizpublicationbusy', 'local_aiquizgen');
        }
        $artifactlock = null;
        try {
            $artifactlock = lock_config::get_lock_factory('local_rayeshcore_artifacts')
                ->get_lock((string) $release['revision']->artifactid, 10);
            if (!$artifactlock) {
                throw new moodle_exception('quizpublicationbusy', 'local_aiquizgen');
            }
            $release = release_authorization::for_publication($courseid, $authorizationid);
            $receipt = $DB->get_record('local_rayeshcore_publications', ['receiptkey' => $key]);
            if ($receipt && ((int) $receipt->approvalid !== (int) $authorization->approvalid
                    || (int) $receipt->revisionid !== (int) $release['revision']->id || $receipt->component !== 'mod_quiz')) {
                throw new moodle_exception('quizpublicationinvalid', 'local_aiquizgen');
            }
            if ($receipt && $receipt->status === 'published') {
                self::native_module($courseid, $receipt);
                return $receipt;
            }
            $draft = json_decode($release['revision']->payloadjson, true, flags: JSON_THROW_ON_ERROR);
            $questions = $draft['questions'] ?? [];
            if (($draft['kind'] ?? '') !== 'quiz_draft' || !$questions) {
                throw new moodle_exception('quizpublicationinvalid', 'local_aiquizgen');
            }
            $settings = $release['settings'];
            $availability = $settings['groupid'] ? json_encode(
                \core_availability\tree::get_root_json(
                    [\availability_group\condition::get_json($settings['groupid'])],
                ),
                JSON_THROW_ON_ERROR,
            ) : null;
            return source_lifecycle::with_lock((int) $draft['sourceRevisionId'], static function () use (
                $courseid,
                $authorizationid,
                $receipt,
                $questions,
                $availability,
                $key,
                $activate,
            ): stdClass {
                $release = release_authorization::for_publication($courseid, $authorizationid);
                if (!$receipt) {
                    $receipt = self::create_hidden($courseid, $release, $questions, $availability, $key);
                }
                if ($activate) {
                    $release = release_authorization::for_publication($courseid, $authorizationid);
                    self::activate($courseid, $receipt, $release, $questions, $availability);
                }
                return $receipt;
            });
        } finally {
            if ($artifactlock) {
                $artifactlock->release();
            }
            $lock->release();
        }
    }

    /**
     * Creates native records while hidden and saves their identity in the same transaction.
     *
     * @param int $courseid native course ID
     * @param array $release authorized revision/settings
     * @param array $questions validated plain-text questions
     * @param string|null $availability native activity restriction
     * @param string $key unique publication key
     * @return stdClass publication receipt
     */
    private static function create_hidden(
        int $courseid,
        array $release,
        array $questions,
        ?string $availability,
        string $key,
    ): stdClass {
        global $DB;

        $settings = $release['settings'];
        $category = $DB->get_record('question_categories', ['id' => $settings['categoryid']], '*', MUST_EXIST);
        $transaction = $DB->start_delegated_transaction();
        try {
            $questionids = [];
            foreach ($questions as $question) {
                $questionids[] = quiz_builder::create_question($courseid, $category, $question, plaintext: true);
            }
            $ids = quiz_builder::create_quiz_with_questions($courseid, $settings['title'], $questionids, [
                'section' => $release['sectionnum'],
                'visible' => 0,
                'timeopen' => $settings['timeopen'],
                'timeclose' => $settings['timeclose'],
                'timelimitseconds' => $settings['timelimit'],
                'attempts' => $settings['attempts'],
                'grade' => $settings['grade'],
                'feedback' => $settings['feedback'],
                'availability' => $availability,
                'groupmode' => $settings['groupid'] ? SEPARATEGROUPS : NOGROUPS,
                'usesavedmarks' => true,
            ]);
            $structure = quiz_settings::create($ids['quizid'])->get_structure();
            foreach ($questionids as $index => $questionid) {
                $version = $DB->get_field('question_versions', 'version', ['questionid' => $questionid], MUST_EXIST);
                $slot = $structure->get_slot_by_number($index + 1);
                $structure->update_slot_version($slot->id, (int) $version);
            }
            $receipt = (object) [
                'revisionid' => $release['revision']->id,
                'approvalid' => $release['authorization']->approvalid,
                'receiptkey' => $key,
                'component' => 'mod_quiz',
                'nativecmid' => $ids['cmid'],
                'nativeinstanceid' => $ids['quizid'],
                'status' => 'publishing_hidden',
                'timecreated' => time(),
                'timemodified' => time(),
            ];
            $receipt->nativehash = self::hidden_state_hash($courseid, $receipt);
            $receipt->id = $DB->insert_record('local_rayeshcore_publications', $receipt);
            $transaction->allow_commit();
            return $receipt;
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        }
    }

    /**
     * Verifies the hidden activity's settings and pinned Question Bank records before showing it.
     *
     * @param int $courseid native course ID
     * @param stdClass $receipt publication receipt
     * @param array $release authorized destination/settings
     * @param array $questions validated questions
     * @param string|null $availability native activity restriction
     */
    private static function activate(
        int $courseid,
        stdClass $receipt,
        array $release,
        array $questions,
        ?string $availability,
    ): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            $module = self::verify_hidden($courseid, $receipt, $release['settings'], $questions, $availability);
            if (!set_coursemodule_visible($module->id, 1, rebuildcache: false)) {
                throw new moodle_exception('quizpublicationinvalid', 'local_aiquizgen');
            }
            self::verify_snapshot($courseid, $receipt);
            $receipt->status = 'published';
            $receipt->timemodified = time();
            $DB->update_record('local_rayeshcore_publications', $receipt);
            // Commit the required cache version with visibility without publishing an uncommitted activity snapshot.
            rebuild_course_cache($courseid, true);
            $transaction->allow_commit();
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        }
    }

    /**
     * Checks staged settings and question marks against the authorization and returns the hidden module.
     *
     * @param int $courseid native course ID
     * @param stdClass $receipt publication receipt
     * @param array $settings authorized settings
     * @param array $questions approved questions
     * @param string|null $availability native activity restriction
     * @return stdClass verified module
     */
    private static function verify_hidden(
        int $courseid,
        stdClass $receipt,
        array $settings,
        array $questions,
        ?string $availability,
    ): stdClass {
        global $DB;

        $module = self::native_module($courseid, $receipt);
        $quiz = $DB->get_record('quiz', ['id' => $module->instance, 'course' => $courseid], '*', MUST_EXIST);
        if ($receipt->status !== 'publishing_hidden' || $module->visible || $quiz->name !== $settings['title']
                || (int) $module->section !== $settings['sectionid'] || ($module->availability ?? null) !== $availability
                || ($settings['groupid'] && (int) groups_get_activity_groupmode($module) !== SEPARATEGROUPS)
                || (float) $quiz->grade !== (float) $settings['grade'] || (int) $quiz->attempts !== $settings['attempts']
                || (int) $quiz->timeopen !== $settings['timeopen'] || (int) $quiz->timeclose !== $settings['timeclose']
                || (int) $quiz->timelimit !== $settings['timelimit']) {
            throw new moodle_exception('quizpublicationinvalid', 'local_aiquizgen');
        }
        $rows = $DB->get_records_sql(
            "SELECT s.slot, s.maxmark, v.questionid, q.qtype, q.name, q.questiontext, q.questiontextformat, b.questioncategoryid
               FROM {quiz_slots} s
               JOIN {question_references} r ON r.itemid = s.id AND r.component = 'mod_quiz' AND r.questionarea = 'slot'
               JOIN {question_bank_entries} b ON b.id = r.questionbankentryid
               JOIN {question_versions} v ON v.questionbankentryid = b.id AND v.version = r.version
               JOIN {question} q ON q.id = v.questionid
              WHERE s.quizid = :quizid AND r.usingcontextid = :contextid
           ORDER BY s.slot",
            ['quizid' => $quiz->id, 'contextid' => \context_module::instance($module->id)->id],
        );
        if (count($rows) !== count($questions) || $DB->count_records('quiz_slots', ['quizid' => $quiz->id]) !== count($questions)) {
            throw new moodle_exception('quizpublicationinvalid', 'local_aiquizgen');
        }
        foreach (array_values($rows) as $index => $row) {
            $expected = $questions[$index];
            if ((int) $row->slot !== $index + 1 || (float) $row->maxmark !== (float) $expected['mark']
                    || (int) $row->questioncategoryid !== $settings['categoryid'] || $row->qtype !== $expected['qtype']
                    || $row->questiontext !== trim($expected['questiontext']) || (int) $row->questiontextformat !== (int) FORMAT_PLAIN) {
                throw new moodle_exception('quizpublicationinvalid', 'local_aiquizgen');
            }
        }

        return $module;
    }

    /**
     * Rejects hidden native edits while the visibility change is still uncommitted.
     *
     * @param int $courseid native course ID
     * @param stdClass $receipt publication receipt
     */
    private static function verify_snapshot(int $courseid, stdClass $receipt): void {
        global $DB;

        if (!$receipt->nativehash || $DB->record_exists('quiz_overrides', ['quiz' => $receipt->nativeinstanceid])
                || !hash_equals($receipt->nativehash, self::hidden_state_hash($courseid, $receipt))) {
            throw new moodle_exception('quizpublicationinvalid', 'local_aiquizgen');
        }
    }

    /**
     * Reads the exact native activity, review options, slots, versions and question options from storage.
     *
     * @param int $courseid native course ID
     * @param stdClass $receipt provisional or saved publication receipt
     * @return string native state fingerprint
     */
    private static function hidden_state_hash(int $courseid, stdClass $receipt): string {
        global $DB;

        $module = self::native_module($courseid, $receipt);
        $quiz = $DB->get_record('quiz', ['id' => $module->instance, 'course' => $courseid], '*', MUST_EXIST);
        // Activation changes these fields itself. All other persisted module and quiz settings must match the stage.
        unset($module->visible, $module->visibleold, $quiz->timemodified);
        $slots = $DB->get_records('quiz_slots', ['quizid' => $quiz->id], 'slot ASC');
        $sections = $DB->get_records('quiz_sections', ['quizid' => $quiz->id], 'firstslot ASC');
        $contextid = \context_module::instance($module->id)->id;
        $questions = [];
        foreach ($slots as $slot) {
            $reference = $DB->get_record('question_references', [
                'usingcontextid' => $contextid,
                'component' => 'mod_quiz',
                'questionarea' => 'slot',
                'itemid' => $slot->id,
            ], '*', MUST_EXIST);
            $version = $DB->get_record('question_versions', [
                'questionbankentryid' => $reference->questionbankentryid,
                'version' => $reference->version,
            ], '*', MUST_EXIST);
            if ($version->status !== \core_question\local\bank\question_version_status::QUESTION_STATUS_READY) {
                throw new moodle_exception('quizpublicationinvalid', 'local_aiquizgen');
            }
            $question = $DB->get_record('question', ['id' => $version->questionid], '*', MUST_EXIST);
            if (question_bank::get_qtype($question->qtype)->get_question_options($question) === false
                    || !isset($question->options)) {
                throw new moodle_exception('quizpublicationinvalid', 'local_aiquizgen');
            }
            $questions[] = [$reference, $version, $question];
        }
        return hash('sha256', json_encode([$module, $quiz, $slots, $sections, $questions], JSON_THROW_ON_ERROR));
    }

    /**
     * Loads the native activity by the receipt's full identity.
     *
     * @param int $courseid native course ID
     * @param stdClass $receipt publication receipt
     * @return stdClass native course module
     */
    private static function native_module(int $courseid, stdClass $receipt): stdClass {
        $module = get_coursemodule_from_id('quiz', $receipt->nativecmid, $courseid, false, IGNORE_MISSING);
        if (!$module || $module->deletioninprogress || (int) $module->instance !== (int) $receipt->nativeinstanceid) {
            throw new moodle_exception('quizpublicationinvalid', 'local_aiquizgen');
        }
        return $module;
    }
}
