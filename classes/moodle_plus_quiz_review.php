<?php
// This file is part of Moodle - https://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_aiquizgen;

use mod_quiz\question\display_options;
use mod_quiz\quiz_attempt;
use mod_quiz\quiz_settings;

defined('MOODLE_INTERNAL') || die();
require_once($CFG->dirroot . '/mod/quiz/locallib.php');

/** Per-learner solution access and confirmation of further attempts. */
final class moodle_plus_quiz_review {
    public const TABLE = 'local_aiquizgen_mpsolution';

    public static function enabled(): bool {
        return \core_component::get_plugin_directory('quizaccess', 'mpsolutions')
            && (int)get_config('quizaccess_mpsolutions', 'version') > 0;
    }

    public static function managed(int $cmid, int $courseid): bool {
        global $DB;
        if (!self::enabled()) {
            return false;
        }
        $publication = $DB->get_field_select(moodle_plus_quizzes::TABLE, 'publication',
            'cmid = ? AND courseid = ? AND released > 0', [$cmid, $courseid]);
        $settings = $publication ? moodle_plus_quizzes::decode($publication) : [];
        return ($settings['mode'] ?? '') === 'graded' && ($settings['feedback'] ?? '') === 'after';
    }

    /** Keep early disclosure within the native review settings the teacher enabled for after close. */
    public static function solution_options(\stdClass $quiz): ?display_options {
        $options = display_options::make_from_quiz($quiz, display_options::AFTER_CLOSE);
        $beforeclose = display_options::DURING | display_options::IMMEDIATELY_AFTER | display_options::LATER_WHILE_OPEN;
        if (!$options->attempt || !($options->rightanswer || $options->generalfeedback || $options->feedback)
                || ($quiz->reviewattempt & ($beforeclose & ~display_options::DURING))
                || (($quiz->reviewrightanswer | $quiz->reviewgeneralfeedback | $quiz->reviewspecificfeedback) & $beforeclose)) {
            return null;
        }
        $options->readonly = true;
        $options->overallfeedback = \question_display_options::HIDDEN;
        return $options;
    }

    /** Work with Moodle's effective overrides and count the same completed attempts as its start flow. */
    public static function attempts(quiz_settings $quiz, int $userid): array {
        $finished = [];
        $active = false;
        $scheduled = false;
        $used = 0;
        foreach (quiz_get_user_attempts($quiz->get_quizid(), $userid, 'all') as $attempt) {
            if ($attempt->state === quiz_attempt::FINISHED) {
                $finished[] = $attempt;
            }
            if (in_array($attempt->state, [quiz_attempt::FINISHED, quiz_attempt::ABANDONED], true)) {
                $used++;
            } else if ($attempt->state === quiz_attempt::NOT_STARTED) {
                $scheduled = true;
            } else {
                $active = true;
            }
        }
        return ['finished' => $finished, 'used' => $used, 'active' => $active, 'scheduled' => $scheduled];
    }

    public static function can_open_early(quiz_settings $quiz, array $attempts, int $now): bool {
        $settings = $quiz->get_quiz();
        return (!$settings->timeclose || $now < $settings->timeclose) && !$attempts['active'] && !$attempts['scheduled']
            && $quiz->get_num_attempts_allowed() > 0 && $attempts['used'] >= $quiz->get_num_attempts_allowed();
    }

    public static function exposure(int $cmid, int $userid): ?\stdClass {
        global $DB;
        return $DB->get_record(self::TABLE, ['cmid' => $cmid, 'userid' => $userid]) ?: null;
    }

    /** The grant applies to the submitted effective limit and deadline. */
    public static function allowance(quiz_settings $quiz): string {
        return hash('sha256', $quiz->get_num_attempts_allowed() . ':' . (int)$quiz->get_quiz()->timeclose);
    }

    public static function lock(int $cmid, int $userid): \core\lock\lock|false {
        return \core\lock\lock_config::get_lock_factory('local_aiquizgen_solution')->get_lock("$cmid:$userid", 5);
    }

    /** Caller holds the learner's solution lock. */
    public static function record_exposure(int $cmid, int $userid, int $attemptid): void {
        global $DB;
        $existing = self::exposure($cmid, $userid);
        if (!$existing) {
            $DB->insert_record(self::TABLE, (object)['cmid' => $cmid, 'userid' => $userid, 'attemptid' => $attemptid,
                'timecreated' => time(), 'approval' => '']);
        } else if ($existing->approval !== '') {
            $DB->set_field(self::TABLE, 'approval', '', ['id' => $existing->id]);
        }
    }

    /** Moodle's native browser and mobile full review emit this after reviewing an attempt. */
    public static function native_reviewed(\mod_quiz\event\attempt_reviewed $event): void {
        if ($event->userid === $event->relateduserid && self::managed($event->contextinstanceid, $event->courseid)) {
            self::record_native_review(quiz_attempt::create($event->objectid));
        }
    }

    public static function module_deleted(\core\event\course_module_deleted $event): void {
        global $DB;
        if (($event->other['modulename'] ?? '') === 'quiz') {
            $DB->delete_records(self::TABLE, ['cmid' => $event->objectid]);
        }
    }

    public static function course_deleted(\core\event\course_deleted $event): void {
        global $DB;
        $DB->delete_records_select(self::TABLE, 'cmid NOT IN (SELECT id FROM {course_modules})');
    }

    public static function user_deleted(\core\event\user_deleted $event): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['userid' => $event->objectid]);
    }

    public static function record_native_review(quiz_attempt $attempt): void {
        $row = $attempt->get_attempt();
        $options = $attempt->get_display_options(true);
        if (!$attempt->is_own_attempt() || $row->preview || $row->state !== quiz_attempt::FINISHED
                || $attempt->get_attempt_state() !== display_options::AFTER_CLOSE || !$options->attempt
                || !($options->rightanswer || $options->generalfeedback || $options->feedback)) {
            return;
        }
        if ($lock = self::lock($attempt->get_cmid(), $row->userid)) {
            try {
                self::record_exposure($attempt->get_cmid(), $row->userid, $row->id);
            } finally {
                $lock->release();
            }
        }
    }

    /** Add the learner's solution links, or the teacher's confirmation entry point, in Moodle's quiz view. */
    public static function quiz_links(\core\hook\output\after_standard_main_region_html_generation $hook): void {
        global $PAGE, $DB, $USER;
        if (!in_array($PAGE->pagetype, ['mod-quiz-view', 'mod-quiz-reviewquestion'], true) || !$PAGE->cm
                || !self::managed($PAGE->cm->id, $PAGE->course->id)) {
            return;
        }
        $cm = $PAGE->cm;
        if ($PAGE->pagetype === 'mod-quiz-reviewquestion') {
            // The native single-question popup does not emit attempt_reviewed.
            if ($id = optional_param('attempt', 0, PARAM_INT)) {
                self::record_native_review(quiz_attempt::create($id));
            }
            return;
        }
        if (has_capability('mod/quiz:manageoverrides', $cm->context)) {
            if ($DB->record_exists(self::TABLE, ['cmid' => $cm->id])) {
                $url = new \moodle_url('/local/aiquizgen/quiz_retry.php', ['id' => $cm->id]);
                $hook->add_html(\html_writer::div(\html_writer::link($url, get_string('quiz_retry_manage', 'local_aiquizgen')),
                    'my-3 pb-5'));
            }
            return;
        }
        if (!is_enrolled($cm->context, $USER, 'mod/quiz:reviewmyattempts', true)) {
            return;
        }
        $quiz = quiz_settings::create_for_cmid($cm->id, $USER->id);
        $attempts = self::attempts($quiz, $USER->id);
        if (!self::solution_options($quiz->get_quiz()) || !self::can_open_early($quiz, $attempts, time())) {
            return;
        }
        $links = [];
        foreach ($attempts['finished'] as $attempt) {
            $url = new \moodle_url('/local/aiquizgen/quiz_solution.php', ['attempt' => $attempt->id]);
            $links[] = \html_writer::link($url, get_string('quiz_solution_attempt', 'local_aiquizgen', $attempt->attempt));
        }
        if ($links) {
            $hook->add_html(\html_writer::div(\html_writer::alist($links, ['class' => 'list-unstyled mb-0']),
                'my-3', ['style' => 'padding-bottom: 6rem']));
        }
    }
}
