<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_aiquizgen;

use mod_quiz\question\display_options;

defined('MOODLE_INTERNAL') || die();
require_once($CFG->libdir . '/grouplib.php');
require_once($CFG->libdir . '/questionlib.php');

/** Publishes a reviewed draft as a native Quiz and pins its reviewed question versions. */
final class moodle_plus_quiz_publication {
    public function __construct(private readonly \stdClass $course) {
    }

    private function can_stage(): bool {
        return has_all_capabilities(['moodle/course:manageactivities', 'mod/quiz:addinstance'],
            \context_course::instance($this->course->id));
    }

    public function options(\stdClass $row): array {
        global $CFG;
        if (!$this->can_stage()) {
            return ['status' => 403];
        }
        $sections = [];
        foreach (get_fast_modinfo($this->course)->get_section_info_all() as $section) {
            if ($section->uservisible) {
                $sections[] = ['id' => (int) $section->id, 'name' => html_to_text(get_section_name($this->course, $section), 0, false),
                    'visible' => (bool) $section->visible];
            }
        }
        $categories = [];
        foreach ($this->categories() as $category) {
            $categories[] = ['id' => (int) $category->id, 'name' => $category->name, 'bank' => $category->bank];
        }
        $groups = empty($CFG->enableavailability) ? [] : array_values(array_map(
            static fn($group) => ['id' => (int) $group->id, 'name' => $group->name], groups_get_all_groups($this->course->id)
        ));
        $settings = $row->publication ? moodle_plus_quizzes::decode($row->publication) : null;
        $activity = $row->cmid ? $this->activity($row) : null;
        $gradeissue = false;
        if ($activity && $activity['released'] && $activity['visible'] && ($settings['mode'] ?? '') === 'graded') {
            $cm = get_fast_modinfo($this->course)->get_cm($activity['id']);
            if (has_capability('moodle/course:manageactivities', $cm->context)) {
                $gradeissue = !$this->verify_grade_item($cm->instance, false);
            }
        }
        return ['status' => 200, 'sections' => $sections, 'categories' => $categories, 'groups' => $groups,
            'settings' => $settings, 'activity' => $activity, 'gradeissue' => $gradeissue,
            'earlysolutions' => moodle_plus_quiz_review::enabled()];
    }

    public function publish(string $notebook, int $id, int $revision, mixed $raw, bool $finish): array {
        global $DB, $CFG;
        if (!$this->can_stage()) {
            return ['status' => 403];
        }
        $lock = moodle_plus_quizzes::lock((string) $id);
        if (!$lock) {
            return ['status' => 409];
        }
        try {
            $service = new moodle_plus_quizzes($this->course);
            $row = $service->get($notebook, $id);
            if (!$row) {
                return ['status' => 404];
            }
            if ((int) $row->revision !== $revision || (int) $row->approved !== $revision) {
                return ['status' => 409];
            }
            $settings = $this->settings($raw);
            $serialized = moodle_plus_quizzes::encode($settings);
            if ($row->cmid && $row->publication !== $serialized) {
                return ['status' => 409];
            }
            if ($row->released) {
                $activity = $this->activity($row);
                return $activity ? ['status' => 200, 'activity' => $activity] : ['status' => 409];
            }
            $section = get_fast_modinfo($this->course)->get_section_info_by_id($settings['section'], IGNORE_MISSING);
            $category = $this->categories()[$settings['category']] ?? null;
            if (!$section || !$section->uservisible || !$category || ($settings['visible'] && !$section->visible)) {
                return ['status' => 404];
            }
            if (!course_allowed_module($this->course, 'quiz')) {
                return ['status' => 403];
            }
            $coursecontext = \context_course::instance($this->course->id);
            if ($settings['visible'] && !has_capability('moodle/course:activityvisibility', $coursecontext)) {
                return ['status' => 403];
            }
            $availability = '';
            if ($settings['group']) {
                if (empty($CFG->enableavailability)
                        || !$DB->record_exists('groups', ['id' => $settings['group'], 'courseid' => $this->course->id])) {
                    return ['status' => 404];
                }
                $availability = json_encode(\core_availability\tree::get_root_json([
                    \availability_group\condition::get_json($settings['group']),
                ], \core_availability\tree::OP_AND, false), JSON_THROW_ON_ERROR);
            }
            $questions = moodle_plus_quiz_questions::clean(moodle_plus_quizzes::decode($row->questions));
            require_once($CFG->dirroot . '/course/modlib.php');
            foreach ($questions as $question) {
                if (!\question_bank::is_qtype_usable($question['qtype'])) {
                    throw new \InvalidArgumentException('question type unavailable');
                }
            }
            if (!$row->cmid) {
                can_add_moduleinfo($this->course, 'quiz', $section->section);
                $transaction = $DB->start_delegated_transaction();
                try {
                    $created = quiz_builder::create_quiz_with_questions($this->course->id, $settings['title'], [], [
                        'section' => $section->section, 'visible' => 0, 'grade' => $settings['mode'] === 'graded' ? 10 : 0,
                        'timeopen' => $settings['open'], 'timeclose' => $settings['close'], 'timelimit' => $settings['minutes'],
                        'attempts' => $settings['attempts'], 'reviewafter' => $settings['feedback'] === 'after',
                        'reviewoptions' => $settings['mode'] === 'graded' ? self::graded_review_form($settings['feedback']) : null,
                        'availability' => $availability, 'preferredbehaviour' => 'deferredfeedback',
                    ]);
                    $row->cmid = $created['cmid'];
                    $row->publication = $serialized;
                    $DB->update_record(moodle_plus_quizzes::TABLE, $row);
                    $transaction->allow_commit();
                } catch (\Throwable $error) {
                    $transaction->rollback($error);
                }
            }
            $cm = get_coursemodule_from_id('quiz', $row->cmid, $this->course->id);
            if (!$cm || $cm->deletioninprogress || $cm->visible || $cm->section != $section->id || !$service->get($notebook, $id)) {
                return ['status' => 409];
            }
            $context = \context_module::instance($cm->id);
            if (!has_capability('moodle/course:manageactivities', $context)
                    || ($settings['visible'] && !has_capability('moodle/course:activityvisibility', $context))) {
                return ['status' => 403];
            }
            $quiz = $DB->get_record('quiz', ['id' => $cm->instance, 'course' => $this->course->id], '*', MUST_EXIST);
            $graded = $settings['mode'] === 'graded';
            $legacyreview = $graded && self::matches_legacy_graded_review($quiz, $settings['feedback']);
            if (!$this->matches($quiz, $cm, $settings, $availability, $legacyreview)
                    || $DB->record_exists('quiz_slots', ['quizid' => $quiz->id])
                    || $DB->record_exists('quiz_attempts', ['quiz' => $quiz->id])) {
                return ['status' => 409];
            }
            if ($graded && !$this->verify_grade_item($quiz->id, true, $settings['visible'])) {
                return ['status' => 409, 'errorcode' => 'quizgradevisibility'];
            }
            $quiz->cmid = $cm->id;
            if (!$finish) {
                return ['status' => 200, 'activity' => $this->activity($row)];
            }
            $transaction = $DB->start_delegated_transaction();
            $gradefailure = new \RuntimeException('quizgradevisibility');
            try {
                if ($legacyreview) {
                    $this->update_staged_review($quiz, $settings['feedback']);
                }
                $ids = [];
                foreach ($questions as $question) {
                    $qid = quiz_builder::create_question($this->course->id, $category,
                        self::native_question($question, count($ids) + 1));
                    quiz_add_quiz_question($qid, $quiz, 0, 1.0);
                    $ids[] = $qid;
                }
                $this->verify_slots($quiz->id, $ids, $context->id);
                \mod_quiz\quiz_settings::create($quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
                if (!$service->get($notebook, $id)) {
                    throw new \RuntimeException('quiz source changed');
                }
                if ($settings['visible'] && !\core_courseformat\formatactions::cm($this->course)->set_visibility($cm->id, 1, 1, false)) {
                    throw new \RuntimeException('quiz visibility');
                }
                if ($graded && !$this->verify_grade_item($quiz->id, !$settings['visible'])) {
                    throw $gradefailure;
                }
                $row->released = time();
                $DB->update_record(moodle_plus_quizzes::TABLE, $row);
                $transaction->allow_commit();
            } catch (\Throwable $error) {
                try {
                    $transaction->rollback($error);
                } catch (\Throwable $rolledback) {
                    if ($rolledback !== $gradefailure) {
                        throw $rolledback;
                    }
                    return ['status' => 409, 'errorcode' => 'quizgradevisibility'];
                }
            }
            rebuild_course_cache($this->course->id, true);
            return ['status' => 200, 'activity' => $this->activity($row)];
        } finally {
            $lock->release();
        }
    }

    /** Limit Question Banks and categories to this course and the actor's current capabilities. */
    private function categories(): array {
        global $DB;
        $banks = [\context_course::instance($this->course->id)->id => format_string($this->course->fullname)];
        foreach (get_fast_modinfo($this->course)->get_instances_of('qbank') as $bank) {
            if ($bank->uservisible && has_capability('mod/qbank:view', $bank->context)) {
                $banks[$bank->context->id] = format_string($bank->name);
            }
        }
        $categories = [];
        foreach ($banks as $contextid => $name) {
            $context = \context::instance_by_id($contextid);
            if (!has_capability('moodle/question:add', $context)
                    || !has_any_capability(['moodle/question:usemine', 'moodle/question:useall'], $context)) {
                continue;
            }
            foreach ($DB->get_records_select('question_categories', 'contextid = ? AND parent <> 0', [$contextid], 'name') as $cat) {
                $cat->bank = html_to_text($name, 0, false);
                $categories[$cat->id] = $cat;
            }
        }
        return $categories;
    }

    private function settings(mixed $raw): array {
        if (!is_array($raw)) {
            throw new \InvalidArgumentException('publication settings');
        }
        $value = [];
        foreach (['section' => [1, PHP_INT_MAX], 'category' => [1, PHP_INT_MAX], 'group' => [0, PHP_INT_MAX],
                'minutes' => [0, 300], 'attempts' => [0, 10], 'open' => [0, PHP_INT_MAX], 'close' => [0, PHP_INT_MAX]] as $key => [$min, $max]) {
            $item = $raw[$key] ?? null;
            if (!is_int($item) || $item < $min || $item > $max) {
                throw new \InvalidArgumentException($key);
            }
            $value[$key] = $item;
        }
        $title = is_string($raw['title'] ?? null) ? trim(clean_param($raw['title'], PARAM_TEXT)) : '';
        if ($title === '' || \core_text::strlen($title) > 255 || !is_bool($raw['visible'] ?? null)
                || !in_array($raw['mode'] ?? null, ['practice', 'graded'], true)
                || !in_array($raw['feedback'] ?? null, ['after', 'hidden'], true)
                || ($value['open'] && $value['close'] && $value['close'] <= $value['open'])) {
            throw new \InvalidArgumentException('publication settings');
        }
        return $value + ['title' => $title, 'visible' => $raw['visible'], 'mode' => $raw['mode'], 'feedback' => $raw['feedback']];
    }

    private function matches(\stdClass $quiz, \stdClass $cm, array $settings, string $availability, bool $legacyreview): bool {
        return $quiz->name === $settings['title'] && (int) $quiz->timeopen === $settings['open']
            && (int) $quiz->timeclose === $settings['close'] && (int) $quiz->timelimit === $settings['minutes'] * 60
            && (int) $quiz->attempts === $settings['attempts'] && (float) $quiz->grade === ($settings['mode'] === 'graded' ? 10.0 : 0.0)
            && $quiz->preferredbehaviour === 'deferredfeedback'
            && ($settings['mode'] === 'graded' ? ($legacyreview || self::matches_graded_review($quiz, $settings['feedback']))
                : ((bool) $quiz->reviewrightanswer === ($settings['feedback'] === 'after')))
            && (string) $cm->availability === $availability;
    }

    /** Native Quiz gets marks in every post-submission window and solutions only after closing. */
    private static function graded_review_form(string $feedback): array {
        $review = ['marksimmediately' => 1, 'marksopen' => 1, 'marksclosed' => 1,
            'maxmarksimmediately' => 1, 'maxmarksopen' => 1, 'maxmarksclosed' => 1];
        if ($feedback === 'after') {
            foreach (['attempt', 'correctness', 'specificfeedback', 'generalfeedback', 'rightanswer'] as $field) {
                $review[$field . 'closed'] = 1;
            }
        }
        return $review;
    }

    private static function matches_graded_review(\stdClass $quiz, string $feedback): bool {
        $marks = display_options::IMMEDIATELY_AFTER | display_options::LATER_WHILE_OPEN | display_options::AFTER_CLOSE;
        $solutions = $feedback === 'after' ? display_options::AFTER_CLOSE : 0;
        return (int)$quiz->reviewmarks === $marks && (int)($quiz->reviewmaxmarks ?? $marks) === $marks
            && (int)$quiz->reviewattempt === (display_options::DURING | $solutions)
            && (int)$quiz->reviewcorrectness === $solutions && (int)$quiz->reviewspecificfeedback === $solutions
            && (int)$quiz->reviewgeneralfeedback === $solutions && (int)$quiz->reviewrightanswer === $solutions
            && !(int)$quiz->reviewoverallfeedback;
    }

    /** Recognize the original, unedited configuration on unfinished stages. */
    private static function matches_legacy_graded_review(\stdClass $quiz, string $feedback): bool {
        $mask = $feedback === 'after'
            ? display_options::IMMEDIATELY_AFTER | display_options::LATER_WHILE_OPEN | display_options::AFTER_CLOSE : 0;
        if ((int)$quiz->reviewattempt !== (display_options::DURING | $mask)
                || !empty($quiz->reviewmaxmarks) || !empty($quiz->reviewoverallfeedback)) {
            return false;
        }
        foreach (['marks', 'correctness', 'specificfeedback', 'generalfeedback', 'rightanswer'] as $field) {
            if ((int)$quiz->{'review' . $field} !== $mask) {
                return false;
            }
        }
        return true;
    }

    private function update_staged_review(\stdClass $quiz, string $feedback): void {
        global $DB;
        $form = (object)self::graded_review_form($feedback);
        $review = (object)['id' => $quiz->id];
        foreach (['attempt', 'marks', 'maxmarks', 'correctness', 'specificfeedback', 'generalfeedback', 'rightanswer'] as $field) {
            if (property_exists($quiz, 'review' . $field)) {
                $review->{'review' . $field} = quiz_review_option_form_to_db($form, $field);
            }
        }
        $review->reviewattempt |= display_options::DURING;
        $DB->update_record('quiz', $review);
    }

    /** Read the persisted grade item and preserve explicit gradebook restrictions. */
    private function verify_grade_item(int $quizid, bool $hidden, bool $goingvisible = false): bool {
        global $CFG;
        require_once($CFG->libdir . '/gradelib.php');
        $item = \grade_item::fetch(['courseid' => $this->course->id, 'itemtype' => 'mod', 'itemmodule' => 'quiz',
            'iteminstance' => $quizid, 'itemnumber' => 0]);
        if (!$item || (int)$item->gradetype !== GRADE_TYPE_VALUE || (float)$item->grademax !== 10.0
                || (float)$item->grademin !== 0.0 || (int)$item->hidden !== (int)$hidden) {
            return false;
        }
        if ($hidden && !$goingvisible) {
            return true;
        }
        for ($category = $item->get_parent_category(); $category; $category = $category->get_parent_category()) {
            if ($category->load_grade_item()->is_hidden()) {
                return false;
            }
        }
        return !$goingvisible || (!$item->is_locked() && !$item->get_locktime());
    }

    /** Pin and verify Moodle's native question references before making the Quiz visible. */
    private function verify_slots(int $quizid, array $ids, int $contextid): void {
        global $DB;
        $slots = array_values($DB->get_records('quiz_slots', ['quizid' => $quizid], 'slot ASC'));
        if (count($slots) !== count($ids)) {
            throw new \RuntimeException('quiz slots');
        }
        $structure = \mod_quiz\quiz_settings::create($quizid)->get_structure();
        foreach ($slots as $index => $slot) {
            $version = $DB->get_record('question_versions', ['questionid' => $ids[$index]], '*', MUST_EXIST);
            $reference = $DB->get_record('question_references', ['component' => 'mod_quiz', 'questionarea' => 'slot',
                'itemid' => $slot->id, 'usingcontextid' => $contextid], '*', MUST_EXIST);
            if ((int) $reference->questionbankentryid !== (int) $version->questionbankentryid) {
                throw new \RuntimeException('quiz slot version');
            }
            $structure->update_slot_version($slot->id, (int) $version->version);
        }
    }

    /** Question editors store plain text, so escape it on transfer to Moodle HTML fields. */
    private static function native_question(array $question, int $number): array {
        $question['name'] = question_name::from_text($question['questiontext'], $number);
        foreach (['questiontext', 'generalfeedback', 'rubric'] as $field) {
            if (isset($question[$field])) {
                $question[$field] = nl2br(s($question[$field]));
            }
        }
        if (isset($question['answers'])) {
            $question['answers'] = array_map(static fn($answer) => ['text' => s($answer['text']), 'iscorrect' => $answer['iscorrect']], $question['answers']);
        }
        if (isset($question['pairs'])) {
            $question['pairs'] = array_map(static fn($pair) => ['question' => s($pair['question']), 'answer' => $pair['answer']], $question['pairs']);
        }
        if (isset($question['items'])) {
            $question['items'] = array_map(s(...), $question['items']);
        }
        if (isset($question['acceptedanswers'])) {
            $question['acceptedanswers'] = array_map(static fn($answer) => str_replace('*', '\\*', $answer), $question['acceptedanswers']);
        }
        if ($question['qtype'] === 'truefalse') {
            $question['feedbacktrue'] = '';
            $question['feedbackfalse'] = '';
        }
        return $question;
    }

    private function activity(\stdClass $row): ?array {
        $cm = get_coursemodule_from_id('quiz', (int) $row->cmid, $this->course->id);
        return $cm && !$cm->deletioninprogress ? ['id' => (int) $cm->id, 'name' => $cm->name, 'visible' => (bool) $cm->visible,
            'released' => (bool) $row->released, 'url' => (new \moodle_url('/mod/quiz/view.php', ['id' => $cm->id]))->out(false)] : null;
    }
}
