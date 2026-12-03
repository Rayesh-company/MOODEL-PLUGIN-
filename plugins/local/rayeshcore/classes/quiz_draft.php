<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use moodle_exception;

/** Validates the processing candidate before Moodle stores it as a quiz draft. */
final class quiz_draft {
    /** @var string[] Native question types available in the qualification contract. */
    private const TYPES = ['multichoice', 'truefalse', 'shortanswer', 'essay', 'match', 'ordering'];

    /**
     * Bind a candidate to the exact authorized bytes and requested configuration.
     *
     * @param array $result processing candidate
     * @param int $sourceid authorized Source Revision identity
     * @param string $fingerprint SHA-256 of the authorized source
     * @param string $text exact source content
     * @param array $configuration job configuration
     * @return array validated plain-text draft and exact evidence
     */
    public static function validate(array $result, int $sourceid, string $fingerprint, string $text, array $configuration): array {
        $language = $configuration['language'] ?? null;
        $count = $configuration['count'] ?? null;
        $types = $configuration['types'] ?? null;
        self::assert_valid(
            in_array($language, ['en', 'fa'], true) && is_int($count) && $count >= 1 && $count <= 20
            && is_array($types) && array_is_list($types) && count($types) >= 1 && count($types) <= $count
        );
        $requested = [];
        foreach ($types as $type) {
            self::assert_valid(in_array($type, self::TYPES, true) && !isset($requested[$type]));
            $requested[$type] = true;
        }

        $totalbytes = strlen($text);
        $coverage = $result['coverage'] ?? null;
        $processedbytes = $coverage['processedBytes'] ?? null;
        $questions = $result['questions'] ?? null;
        self::assert_valid(
            ($result['kind'] ?? null) === 'quiz_draft' && $sourceid > 0 && ($result['sourceRevisionId'] ?? null) === $sourceid
            && ($result['fingerprint'] ?? null) === $fingerprint && hash_equals($fingerprint, hash('sha256', $text))
            && ($result['language'] ?? null) === $language && ($coverage['totalBytes'] ?? null) === $totalbytes
            && is_int($processedbytes) && $processedbytes > 0 && $processedbytes <= $totalbytes
            && is_array($questions) && array_is_list($questions) && count($questions) === $count
        );

        $validated = [];
        $coveredtypes = [];
        foreach ($questions as $question) {
            self::assert_valid(is_array($question));
            $question = self::validate_question($question);
            $qtype = $question['qtype'];
            $quote = $question['evidence']['quote'];
            self::assert_valid(isset($requested[$qtype]) && $question['evidence']['sourceRevisionId'] === $sourceid
                && strlen($quote) <= $processedbytes && str_contains($text, $quote));
            $validated[] = $question;
            $coveredtypes[$qtype] = true;
        }
        self::assert_valid(count($coveredtypes) === count($requested));

        return [
            'kind' => 'quiz_draft',
            'sourceRevisionId' => $sourceid,
            'fingerprint' => $fingerprint,
            'language' => $language,
            'coverage' => ['processedBytes' => $processedbytes, 'totalBytes' => $totalbytes],
            'questions' => $validated,
        ];
    }

    /**
     * Normalize a question after an edit or before qualifying its source provenance.
     *
     * A caller persisting generated content verifies the evidence against the authorized Source Revision.
     * A caller persisting teacher changes preserves the evidence from the existing draft.
     *
     * @param array $question candidate fields
     * @return array validated question
     */
    public static function validate_question(array $question): array {
        $qtype = $question['qtype'] ?? null;
        self::assert_valid(in_array($qtype, self::TYPES, true));
        $mark = $question['mark'] ?? null;
        self::assert_valid((is_int($mark) || is_float($mark)) && is_finite((float) $mark) && $mark > 0 && $mark <= 100);
        $defaultmark = $question['defaultmark'] ?? $mark;
        self::assert_valid((is_int($defaultmark) || is_float($defaultmark)) && (float) $defaultmark === (float) $mark);

        $evidence = $question['evidence'] ?? null;
        $sourceid = $evidence['sourceRevisionId'] ?? null;
        self::assert_valid(is_int($sourceid) && $sourceid > 0);
        // Evidence is quoted literally, including any markup in the source document.
        $quote = self::text($evidence['quote'] ?? null, 24000, evidence: true);

        $name = self::text($question['name'] ?? null, 1020);
        self::assert_valid(mb_strlen($name, 'UTF-8') <= 255);
        return [
            'qtype' => $qtype,
            'name' => $name,
            'questiontext' => self::text($question['questiontext'] ?? null, 6000),
            'generalfeedback' => self::text($question['generalfeedback'] ?? null, 6000, allowempty: true),
            'mark' => $mark,
            'defaultmark' => $mark,
            'evidence' => ['sourceRevisionId' => $sourceid, 'quote' => $quote],
        ] + match ($qtype) {
            'multichoice' => ['answers' => self::choices($question['answers'] ?? null)],
            'truefalse' => [
                'correctanswer' => self::boolean($question['correctanswer'] ?? null),
                'feedbacktrue' => self::text($question['feedbacktrue'] ?? null, 6000, allowempty: true),
                'feedbackfalse' => self::text($question['feedbackfalse'] ?? null, 6000, allowempty: true),
            ],
            'shortanswer' => ['acceptedanswers' => self::distinct_text($question['acceptedanswers'] ?? null, 1, 16, 1020)],
            'essay' => ['rubric' => self::text($question['rubric'] ?? null, 6000)],
            'match' => ['pairs' => self::pairs($question['pairs'] ?? null)],
            'ordering' => ['items' => self::distinct_text($question['items'] ?? null, 3, 8, 3200)],
        };
    }

    /**
     * Validate single-choice answers using the native builder's grading convention.
     *
     * @param mixed $value candidate answers
     * @return array validated answers
     */
    private static function choices(mixed $value): array {
        $answers = [];
        $correctcount = 0;
        foreach (self::bounded_list($value, 2, 8) as $answer) {
            self::assert_valid(is_array($answer));
            $correct = self::boolean($answer['iscorrect'] ?? null);
            $correctcount += (int) $correct;
            $answers[] = [
                'text' => self::text($answer['text'] ?? null, 3200),
                'iscorrect' => $correct,
                'feedback' => self::text($answer['feedback'] ?? null, 6000, allowempty: true),
            ];
        }
        self::assert_valid($correctcount === 1);
        self::require_distinct(array_column($answers, 'text'));
        return $answers;
    }

    /**
     * Validate a minimum of three distinctly matchable pairs.
     *
     * @param mixed $value candidate pairs
     * @return array validated pairs
     */
    private static function pairs(mixed $value): array {
        $pairs = [];
        foreach (self::bounded_list($value, 3, 8) as $pair) {
            self::assert_valid(is_array($pair));
            $pairs[] = [
                'question' => self::text($pair['question'] ?? null, 3200),
                'answer' => self::text($pair['answer'] ?? null, 3200),
            ];
        }
        self::require_distinct(array_column($pairs, 'question'));
        self::require_distinct(array_column($pairs, 'answer'));
        return $pairs;
    }

    /**
     * Validate a bounded list of distinct plain-text strings.
     *
     * @param mixed $value candidate list
     * @param int $min lower length bound
     * @param int $max upper length bound
     * @param int $maxbytes per-item byte limit
     * @return string[] validated input
     */
    private static function distinct_text(mixed $value, int $min, int $max, int $maxbytes): array {
        $items = array_map(static fn(mixed $item): string => self::text($item, $maxbytes), self::bounded_list($value, $min, $max));
        self::require_distinct($items);
        return $items;
    }

    /**
     * Check for duplicates under the native case-insensitive grading convention.
     *
     * @param string[] $items comparable text
     */
    private static function require_distinct(array $items): void {
        $normalized = array_map(static fn(string $item): string => mb_strtolower(trim($item), 'UTF-8'), $items);
        self::assert_valid(count($normalized) === count(array_unique($normalized)));
    }

    /**
     * Validate collection type and size.
     *
     * @param mixed $value candidate list
     * @param int $min lower length bound
     * @param int $max upper length bound
     * @return array validated list
     */
    private static function bounded_list(mixed $value, int $min, int $max): array {
        self::assert_valid(is_array($value) && array_is_list($value) && count($value) >= $min && count($value) <= $max);
        return $value;
    }

    /**
     * Validate an exact JSON boolean.
     *
     * @param mixed $value proposed flag
     * @return bool validated flag
     */
    private static function boolean(mixed $value): bool {
        self::assert_valid(is_bool($value));
        return $value;
    }

    /**
     * Bound plain text without modifying scientific expressions or exact evidence bytes.
     *
     * @param mixed $value candidate text
     * @param int $maxbytes byte limit
     * @param bool $allowempty empty text is valid
     * @param bool $evidence literal source text
     * @return string validated text for escaped rendering
     */
    private static function text(mixed $value, int $maxbytes, bool $allowempty = false, bool $evidence = false): string {
        self::assert_valid(
            is_string($value) && strlen($value) <= $maxbytes && ($allowempty || trim($value) !== '')
            && preg_match('//u', $value) === 1 && !preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)
            && ($evidence || !preg_match('/<\/?(?:script|iframe|style|object|embed|svg|math|img|link|meta|input|form|base)\b/i', $value))
        );
        return $value;
    }

    /**
     * Fail the processing result without exposing its contents.
     *
     * @param bool $condition accepted candidate property
     */
    private static function assert_valid(bool $condition): void {
        if (!$condition) {
            throw new moodle_exception('artifactinvalid', 'local_rayeshcore');
        }
    }
}
