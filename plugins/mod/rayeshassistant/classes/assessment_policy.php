<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace mod_rayeshassistant;

use mod_quiz\quiz_attempt;
use mod_quiz\quiz_settings;
use stdClass;

/** Determines the current student's protection from native Quiz records without changing attempts. */
final class assessment_policy {
    /** Return whether an accessible graded assessment is active for the current learner. */
    public static function blocks(int $courseid): bool {
        global $CFG, $DB, $USER;

        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        require_once($CFG->dirroot . '/mod/quiz/accessrule/numattempts/rule.php');
        require_once($CFG->dirroot . '/mod/quiz/accessrule/delaybetweenattempts/rule.php');

        $context = \context_course::instance($courseid);
        if (!is_enrolled($context, $USER, '', true)) {
            return false;
        }
        $graded = $DB->get_records_select('quiz', 'course = :course AND grade > 0', ['course' => $courseid], '', 'id');
        if (!$graded) {
            return false;
        }
        $quizzes = [];
        foreach (get_fast_modinfo($courseid)->get_instances_of('quiz') as $cm) {
            if (isset($graded[$cm->instance]) && $cm->visible && $cm->uservisible && !$cm->deletioninprogress
                    && has_all_capabilities(['mod/quiz:view', 'mod/quiz:attempt'], $cm->context, $USER)) {
                $quizzes[$cm->instance] = $cm;
            }
        }
        if (!$quizzes) {
            return false;
        }

        $attempts = [];
        foreach (quiz_get_user_attempts(array_keys($quizzes), $USER->id, 'all') as $attempt) {
            $attempts[$attempt->quiz][] = $attempt;
        }
        $now = time();
        foreach ($quizzes as $cm) {
            $settings = quiz_settings::create_for_cmid((int) $cm->id, (int) $USER->id);
            if (!$settings->is_preview_user() && $settings->has_questions()
                    && self::active($settings, $attempts[$cm->instance] ?? [], $now)) {
                return true;
            }
        }
        return false;
    }

    /** Determine whether the learner has an unfinished attempt or can start another one now. */
    private static function active(quiz_settings $settings, array $attempts, int $now): bool {
        $quiz = $settings->get_quiz();
        $last = end($attempts);
        $open = $now >= (int) $quiz->timeopen && (!(int) $quiz->timeclose || $now <= (int) $quiz->timeclose);
        if ($last && $last->state === quiz_attempt::NOT_STARTED) {
            return $open;
        }
        if ($last && in_array($last->state, [quiz_attempt::IN_PROGRESS, quiz_attempt::OVERDUE], true)) {
            $deadline = $settings->get_access_manager($now)->get_end_time($last);
            if ($now >= (int) $quiz->timeopen && ($deadline === false || $now < $deadline
                    || ($quiz->overduehandling === 'graceperiod' && $now < $deadline + (int) $quiz->graceperiod))) {
                return true;
            }
            if ($deadline !== false) {
                // Moodle can close this stale attempt on the next visit. Evaluate delay rules without writing it.
                $last = clone $last;
                if ($last->state === quiz_attempt::OVERDUE || $quiz->overduehandling === 'graceperiod') {
                    $deadline += (int) $quiz->graceperiod;
                }
                $last->timefinish = $deadline;
            }
        }
        return $open && self::can_start($settings, count($attempts), $last, $now);
    }

    /** Run only pure native rules for the number of attempts and the delay between them. */
    private static function can_start(quiz_settings $settings, int $attempts, stdClass|false $last, int $now): bool {
        // The general access check can change SEB session/layout state or use the Assistant's current IP address.
        $cap = \quizaccess_numattempts::make($settings, $now, false);
        $delay = \quizaccess_delaybetweenattempts::make($settings, $now, false);
        return !$cap?->prevent_new_attempt($attempts, $last) && !$delay?->prevent_new_attempt($attempts, $last);
    }
}
