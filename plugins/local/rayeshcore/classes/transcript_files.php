<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

/** Renders reviewed transcript text and WebVTT from the same time-anchored segments. */
final class transcript_files {
    public const TEXT = 'transcript.txt';
    public const CAPTIONS = 'captions.vtt';

    /**
     * Generate both native files using only explicitly approved caption text.
     *
     * @param array $draft validated and reviewed transcript
     * @return array file name to complete UTF-8 bytes
     */
    public static function render(array $draft, string $format = 'timestamped'): array {
        $entries = [];
        $cues = ['WEBVTT'];
        foreach ($draft['segments'] as $segment) {
            $start = self::time($segment['startMs']);
            $end = self::time($segment['endMs']);
            $text = preg_replace('/\s+/u', ' ', trim($segment['text']));
            $entries[$segment['startMs']] = "[$start – $end]\n$text";
            // Encode the cue delimiter and any markup in the teacher's plain text.
            $text = htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $language = $segment['language'];
            $cues[] = "$start --> $end\n<lang $language>$text</lang>";
        }
        foreach ($draft['coverage']['missingRanges'] as $range) {
            $start = self::time($range['startMs']);
            $end = self::time($range['endMs']);
            $entries[$range['startMs']] = "[$start – $end]";
        }
        if ($format === 'plain') {
            return [self::TEXT => implode("\n\n", array_column($draft['segments'], 'text')) . "\n"];
        }
        ksort($entries, SORT_NUMERIC);
        return [self::TEXT => implode("\n\n", $entries) . "\n", self::CAPTIONS => implode("\n\n", $cues) . "\n"];
    }

    /** @return string Exact millisecond cue timestamp. */
    private static function time(int $milliseconds): string {
        return sprintf('%02d:%02d:%02d.%03d', intdiv($milliseconds, 3600000), intdiv($milliseconds % 3600000, 60000),
            intdiv($milliseconds % 60000, 1000), $milliseconds % 1000);
    }
}
