<?php
// This file is part of Moodle - https://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_aiquizgen\moodle_plus_quiz_review;
use mod_quiz\local\access_rule_base;
use mod_quiz\quiz_attempt;
use mod_quiz\quiz_settings;

defined('MOODLE_INTERNAL') || die();

/** Require teacher confirmation before starting another attempt after solutions were shown. */
final class quizaccess_mpsolutions extends access_rule_base {
    public static function make(quiz_settings $quizobj, $timenow, $canignoretimelimits) {
        global $USER;
        return !$quizobj->is_preview_user() && moodle_plus_quiz_review::exposure($quizobj->get_cm()->id, $USER->id)
            ? new self($quizobj, $timenow) : null;
    }

    public function prevent_new_attempt($numprevattempts, $lastattempt) {
        if (($this->quiz->attempts && $numprevattempts >= $this->quiz->attempts)
                || ($this->quiz->timeclose && $this->timenow > $this->quiz->timeclose)) {
            return false; // The native attempt and deadline rules already apply.
        }
        return $this->confirmation_message();
    }

    public function prevent_access() {
        global $DB, $USER;
        // Moodle can allocate an attempt before the learner starts it.
        if ($DB->record_exists('quiz_attempts', ['quiz' => $this->quiz->id, 'userid' => $USER->id, 'preview' => 0,
                'state' => quiz_attempt::NOT_STARTED])) {
            return $this->confirmation_message();
        }
        return false;
    }

    private function confirmation_message(): string|false {
        global $USER;
        $exposure = moodle_plus_quiz_review::exposure($this->quizobj->get_cm()->id, $USER->id);
        if ($exposure && !hash_equals($exposure->approval, moodle_plus_quiz_review::allowance($this->quizobj))) {
            return get_string('quiz_retry_wait', 'local_aiquizgen');
        }
        return false;
    }
}
