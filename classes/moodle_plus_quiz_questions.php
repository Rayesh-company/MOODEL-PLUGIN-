<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_aiquizgen;

/** Validates the shared plain-text format used for generated and edited questions. */
final class moodle_plus_quiz_questions {
    public const TYPES = ['multichoice', 'truefalse', 'shortanswer', 'essay', 'match', 'ordering'];

    /** Return a canonical list or reject an incomplete or unsupported question. */
    public static function clean(array $questions): array {
        if (!array_is_list($questions) || !$questions || count($questions) > 20) {
            throw new \InvalidArgumentException('questions');
        }
        return array_map(self::question(...), $questions);
    }

    private static function question(mixed $value): array {
        if (!is_array($value) || !in_array($value['qtype'] ?? null, self::TYPES, true)) {
            throw new \InvalidArgumentException('question type');
        }
        $type = $value['qtype'];
        $question = [
            'qtype' => $type,
            'questiontext' => self::text($value['questiontext'] ?? null, 4000),
            'generalfeedback' => self::text($value['generalfeedback'] ?? '', 2000, true),
        ];
        switch ($type) {
            case 'multichoice':
                $answers = self::items($value['answers'] ?? null, 2);
                $answers = array_map(static function (mixed $answer): array {
                    if (!is_array($answer) || !is_bool($answer['iscorrect'] ?? null)) {
                        throw new \InvalidArgumentException('correct answer');
                    }
                    return ['text' => self::text($answer['text'] ?? null, 500), 'iscorrect' => $answer['iscorrect']];
                }, $answers);
                if (count(array_filter(array_column($answers, 'iscorrect'))) !== 1
                        || count(array_unique(array_column($answers, 'text'))) !== count($answers)) {
                    throw new \InvalidArgumentException('distinct choices and exactly one correct answer');
                }
                $question['answers'] = $answers;
                break;
            case 'truefalse':
                if (!is_bool($value['correctanswer'] ?? null)) {
                    throw new \InvalidArgumentException('true or false answer');
                }
                $question['correctanswer'] = $value['correctanswer'];
                break;
            case 'shortanswer':
                $question['acceptedanswers'] = self::distinct($value['acceptedanswers'] ?? null, 1);
                break;
            case 'essay':
                $question['rubric'] = self::text($value['rubric'] ?? null, 4000);
                break;
            case 'match':
                $pairs = array_map(static function (mixed $pair): array {
                    if (!is_array($pair)) {
                        throw new \InvalidArgumentException('matching pair');
                    }
                    return ['question' => self::text($pair['question'] ?? null, 500), 'answer' => self::text($pair['answer'] ?? null, 500)];
                }, self::items($value['pairs'] ?? null, 3));
                if (count(array_unique(array_column($pairs, 'question'))) !== count($pairs)) {
                    throw new \InvalidArgumentException('distinct matching prompts');
                }
                $question['pairs'] = $pairs;
                break;
            case 'ordering':
                $question['items'] = self::distinct($value['items'] ?? null, 3);
                break;
        }
        return $question;
    }

    private static function distinct(mixed $value, int $min): array {
        $items = array_map(static fn($item) => self::text($item, 500), self::items($value, $min));
        if (count(array_unique($items)) !== count($items)) {
            throw new \InvalidArgumentException('distinct answers');
        }
        return $items;
    }

    private static function items(mixed $value, int $min): array {
        if (!is_array($value) || !array_is_list($value) || count($value) < $min || count($value) > 8) {
            throw new \InvalidArgumentException('answer list');
        }
        return $value;
    }

    private static function text(mixed $value, int $max, bool $optional = false): string {
        if (!is_string($value) || \core_text::strlen($value) > $max || (!$optional && trim($value) === '')) {
            throw new \InvalidArgumentException('question text');
        }
        return trim($value);
    }
}
