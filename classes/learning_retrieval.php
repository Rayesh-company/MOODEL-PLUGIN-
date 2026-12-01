<?php
// This file is part of Moodle - http://moodle.org/
// GNU General Public License, version 3 or later.

namespace local_aiquizgen;

defined('MOODLE_INTERNAL') || die();

/** Bounded Persian/English lexical retrieval, followed by optional local evidence selection. */
final class learning_retrieval {
    public static function terms(string $text): array {
        $text = mb_strtolower(strtr($text, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', '‌' => ' ']), 'UTF-8');
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', $text);
        $tokens = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        $stop = explode(' ', 'a an the is are was were what how why when where who which do does can of to in on for and or with about explain define please چیست چگونه چرا کجا چه که را در از به و یا این آن برای است هستند تعریف توضیح کنید شود می با یک');
        return array_values(array_unique(array_filter($tokens, static function($token) use ($stop) {
            return mb_strlen($token) >= 2 && !in_array($token, $stop, true);
        })));
    }

    public static function rank(string $question, array $sources, int $limit = 8): array {
        $terms = array_slice(self::terms($question), 0, 30);
        if (!$terms) {
            return [];
        }
        $matches = [];
        foreach ($sources as $source) {
            // Overlapping windows avoid losing evidence at line or paragraph boundaries.
            $text = $source['text'];
            $length = mb_strlen($text);
            for ($offset = 0; $offset < $length; $offset += 650) {
                $chunk = trim(mb_substr($text, $offset, 850));
                $words = self::terms($chunk);
                $score = count(array_intersect($terms, $words));
                if ($score < min(2, count($terms))) {
                    continue;
                }
                $matches[] = ['text' => $chunk, 'score' => $score,
                    'name' => $source['name'], 'url' => $source['url']];
                // Keep memory and sort cost bounded for large courses.
                usort($matches, static fn($a, $b) => $b['score'] <=> $a['score']);
                $matches = array_slice($matches, 0, $limit);
            }
        }
        return $matches;
    }

    public static function select(array $candidates, array $indices): array {
        $result = [];
        foreach (array_unique(array_filter($indices, 'is_int')) as $index) {
            if ($index >= 0 && isset($candidates[$index])) {
                $result[] = $candidates[$index];
            }
            if (count($result) >= 3) {
                break;
            }
        }
        return $result;
    }
}
