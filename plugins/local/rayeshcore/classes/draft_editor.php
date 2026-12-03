<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use core_text;
use moodle_exception;
use stdClass;

/** Reads and revises source-grounded quiz drafts for authorized Studio teachers. */
final class draft_editor {
    /**
     * Loads one exact revision and checks that its source remains available.
     *
     * @param int $courseid course context
     * @param int $revisionid exact Artifact Revision to read
     * @return array{revision:stdClass,draft:array,sourceids:array}
     */
    public static function read(int $courseid, int $revisionid): array {
        $context = studio_access::require_course($courseid);
        if (!has_any_capability(['local/rayeshcore:approve', 'local/rayeshcore:release'], $context)) {
            require_capability('local/rayeshcore:manageartifacts', $context);
        }
        $revision = artifact_registry::get_revision($courseid, $revisionid);
        $draft = json_decode($revision->payloadjson, true, flags: JSON_THROW_ON_ERROR);
        $sourceids = json_decode($revision->sourcejson, true, flags: JSON_THROW_ON_ERROR);
        if (($draft['kind'] ?? '') !== 'quiz_draft' || !is_array($draft['questions'] ?? null)) {
            throw new moodle_exception('artifactunavailable', 'local_rayeshcore');
        }
        foreach ($sourceids as $sourceid) {
            source_registry::resolve($courseid, $sourceid);
        }
        return ['revision' => $revision, 'draft' => $draft, 'sourceids' => $sourceids];
    }

    /**
     * List immutable revision identities from newest to oldest.
     *
     * @param int $courseid course context
     * @param int $revisionid one authorized revision belonging to the quiz
     * @return stdClass[]
     */
    public static function history(int $courseid, int $revisionid): array {
        global $DB;

        $snapshot = self::read($courseid, $revisionid);
        return $DB->get_records(
            'local_rayeshcore_artifact_revs',
            ['artifactid' => $snapshot['revision']->artifactid],
            'revisionno DESC',
            'id, revisionno, timecreated',
        );
    }

    /**
     * Get one question in the exact displayed draft.
     *
     * @param array $draft stored quiz draft
     * @param int $index zero-based question position
     * @return array
     */
    public static function question_at(array $draft, int $index): array {
        $question = $draft['questions'][$index] ?? null;
        if (!is_array($question)) {
            throw new moodle_exception('artifactunavailable', 'local_rayeshcore');
        }
        return $question;
    }

    /**
     * Describe the same editable fields for form rendering and validation.
     *
     * @param array $question stored question
     * @return array fields keyed by input name
     */
    public static function fields(array $question): array {
        $fields = [];
        $add = static function (
            string $key,
            string $label,
            array $path,
            int $limit,
            bool $required = true,
            ?int $position = null,
        ) use (&$fields, $question): void {
            $value = $question;
            foreach ($path as $part) {
                $value = $value[$part];
            }
            $fields[$key] = [
                'label' => get_string('draftedit_' . $label, 'local_rayeshcore', $position),
                'value' => (string) $value,
                'path' => $path,
                'limit' => $limit,
                'required' => $required,
            ];
        };
        $add('name', 'name', ['name'], 255);
        $add('questiontext', 'text', ['questiontext'], 2000);
        $add('mark', 'mark', ['mark'], 8);
        $add('generalfeedback', 'feedback', ['generalfeedback'], 2000, false);

        switch ($question['qtype']) {
            case 'truefalse':
                $add('feedbacktrue', 'feedbacktrue', ['feedbacktrue'], 2000, false);
                $add('feedbackfalse', 'feedbackfalse', ['feedbackfalse'], 2000, false);
                $fields['correctanswer'] = [
                    'label' => get_string('draftedit_correct', 'local_rayeshcore'),
                    'value' => $question['correctanswer'] ? '1' : '0',
                    'options' => [0 => get_string('false', 'qtype_truefalse'), 1 => get_string('true', 'qtype_truefalse')],
                ];
                break;
            case 'multichoice':
                $options = [];
                $correct = '';
                foreach ($question['answers'] as $index => $answer) {
                    $add('answer_' . $index, 'option', ['answers', $index, 'text'], 800, true, $index + 1);
                    $add('answerfeedback_' . $index, 'optionfeedback', ['answers', $index, 'feedback'], 2000, false, $index + 1);
                    $options[$index] = get_string('draftedit_option', 'local_rayeshcore', $index + 1);
                    if ($answer['iscorrect']) {
                        $correct = (string) $index;
                    }
                }
                $fields['correctoption'] = [
                    'label' => get_string('draftedit_correct', 'local_rayeshcore'), 'value' => $correct, 'options' => $options,
                ];
                break;
            case 'shortanswer':
                foreach ($question['acceptedanswers'] as $index => $unused) {
                    $add('acceptedanswer_' . $index, 'option', ['acceptedanswers', $index], 800, true, $index + 1);
                }
                break;
            case 'essay':
                $add('rubric', 'rubric', ['rubric'], 2000);
                break;
            case 'match':
                foreach ($question['pairs'] as $index => $unused) {
                    $add('pairterm_' . $index, 'term', ['pairs', $index, 'question'], 800, true, $index + 1);
                    $add('pairanswer_' . $index, 'pairanswer', ['pairs', $index, 'answer'], 800, true, $index + 1);
                }
                break;
            case 'ordering':
                foreach ($question['items'] as $index => $unused) {
                    $add('item_' . $index, 'item', ['items', $index], 800, true, $index + 1);
                }
                break;
            default:
                throw new moodle_exception('draftedit_invalid', 'local_rayeshcore');
        }
        return $fields;
    }

    /**
     * Save an edited question in a new revision.
     *
     * @param int $courseid course context
     * @param int $revisionid revision displayed by the editor
     * @param int $index zero-based question position
     * @param array $values posted fields
     * @return stdClass new revision
     */
    public static function edit_question(int $courseid, int $revisionid, int $index, array $values): stdClass {
        $snapshot = self::read($courseid, $revisionid);
        $question = self::question_at($snapshot['draft'], $index);
        foreach (self::fields($question) as $key => $field) {
            if (!isset($values[$key]) || !is_string($values[$key])) {
                throw new moodle_exception('draftedit_invalid', 'local_rayeshcore');
            }
            $value = trim($values[$key]);
            if (isset($field['options'])) {
                if (!array_key_exists($value, $field['options'])) {
                    throw new moodle_exception('draftedit_invalid', 'local_rayeshcore');
                }
                if ($key === 'correctanswer') {
                    $question['correctanswer'] = $value === '1';
                } else {
                    foreach ($question['answers'] as $position => &$answer) {
                        $answer['iscorrect'] = (string) $position === $value;
                    }
                    unset($answer);
                }
                continue;
            }
            if (($field['required'] && $value === '') || core_text::strlen($value) > $field['limit']
                    || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
                throw new moodle_exception('draftedit_invalid', 'local_rayeshcore');
            }
            if ($key === 'mark') {
                if (!preg_match('/\A\d{1,3}(?:\.\d{1,3})?\z/', $value) || (float) $value <= 0 || (float) $value > 100) {
                    throw new moodle_exception('draftedit_invalid', 'local_rayeshcore');
                }
                $question['mark'] = $question['defaultmark'] = (float) $value;
                continue;
            }
            $target = &$question;
            foreach ($field['path'] as $part) {
                $target = &$target[$part];
            }
            $target = $value;
            unset($target);
        }
        $snapshot['draft']['questions'][$index] = self::validate_question($question);
        return self::append($courseid, $snapshot);
    }

    /**
     * Remove a question in the next revision and retain the prior version.
     *
     * @param int $courseid course context
     * @param int $revisionid revision displayed by the editor
     * @param int $index zero-based question position
     * @return stdClass new revision
     */
    public static function remove_question(int $courseid, int $revisionid, int $index): stdClass {
        $snapshot = self::read($courseid, $revisionid);
        self::question_at($snapshot['draft'], $index);
        if (count($snapshot['draft']['questions']) === 1) {
            throw new moodle_exception('draftedit_lastquestion', 'local_rayeshcore');
        }
        array_splice($snapshot['draft']['questions'], $index, 1);
        return self::append($courseid, $snapshot);
    }

    /**
     * Replace only the selected question with a validated processing result.
     *
     * @param int $courseid course context
     * @param int $revisionid revision captured at job submission
     * @param int $index zero-based question position
     * @param array $question validated question returned by quiz processing
     * @return stdClass new revision
     */
    public static function apply_regeneration(int $courseid, int $revisionid, int $index, array $question): stdClass {
        $snapshot = self::read($courseid, $revisionid);
        $previous = self::question_at($snapshot['draft'], $index);
        if (($question['qtype'] ?? null) !== $previous['qtype']
                || ($question['evidence']['sourceRevisionId'] ?? null) !== $snapshot['draft']['sourceRevisionId']) {
            throw new moodle_exception('draftedit_invalid', 'local_rayeshcore');
        }
        $question = array_replace($question, array_intersect_key(
            $previous,
            array_flip(['name', 'mark', 'defaultmark']),
        ));
        $snapshot['draft']['questions'][$index] = self::validate_question($question);
        return self::append($courseid, $snapshot);
    }

    /**
     * Apply the shared quiz validation and return the error used by the editor.
     *
     * @param array $question edited question
     * @return array validated question
     */
    private static function validate_question(array $question): array {
        try {
            return quiz_draft::validate_question($question);
        } catch (moodle_exception) {
            throw new moodle_exception('draftedit_invalid', 'local_rayeshcore');
        }
    }

    /**
     * Append to the currently displayed revision only if it is still the latest.
     *
     * @param int $courseid course context
     * @param array $snapshot authorized revision and changed draft
     * @return stdClass new revision
     */
    private static function append(int $courseid, array $snapshot): stdClass {
        return artifact_registry::add_revision(
            $courseid,
            (int) $snapshot['revision']->artifactid,
            $snapshot['draft'],
            $snapshot['sourceids'],
            (int) $snapshot['revision']->id,
        );
    }
}
