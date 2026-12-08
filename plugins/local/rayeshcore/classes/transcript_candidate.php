<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use moodle_exception;

/** Validates the exact Source Revision, timing and coverage of a transcript candidate. */
final class transcript_candidate {
    /** Partition a recording into reviewable revisions without discarding utterances or original time anchors. */
    public static function review_parts(array $segments): array {
        $parts = [];
        $part = [];
        $bytes = 0;
        foreach ($segments as $segment) {
            $size = strlen($segment['text'] ?? '');
            if ($part && (count($part) >= 200 || $bytes + $size > 40000)) {
                $parts[] = $part;
                $part = [];
                $bytes = 0;
            }
            $part[] = $segment;
            $bytes += $size;
        }
        if ($part) {
            $parts[] = $part;
        }
        return $parts;
    }

    /**
     * Normalize allowed plain-text segments and verify the submitted coverage partition.
     *
     * @param mixed $result processing completion
     * @param int $sourceid exact Moodle Source Revision
     * @param string $fingerprint SHA-256 of exact native recording
     * @param int $duration total duration in milliseconds
     * @param array $range half-open interval selected for generation
     * @return array validated candidate
     */
    public static function validate(mixed $result, int $sourceid, string $fingerprint, int $duration, array $range): array {
        $start = $range['startMs'] ?? null;
        $end = $range['endMs'] ?? null;
        if ($sourceid < 1 || !preg_match('/\A[0-9a-f]{64}\z/', $fingerprint) || $duration < 1
                || !is_int($start) || !is_int($end) || $start < 0 || $end <= $start || $end > $duration
                || !is_array($result) || ($result['kind'] ?? '') !== 'transcript_candidate'
                || ($result['sourceRevisionId'] ?? null) !== $sourceid || ($result['fingerprint'] ?? null) !== $fingerprint
                || ($result['durationMs'] ?? null) !== $duration || !self::ranges_match([$result['requestedRange'] ?? null], [$range])) {
            self::invalid();
        }
        $result['requestedRange'] = ['startMs' => $start, 'endMs' => $end];
        $normalized = self::revise_segments($result, $result['segments'] ?? null);
        $coverage = $result['coverage'] ?? null;
        if (!is_array($coverage) || !self::ranges_match($coverage['coveredRanges'] ?? null, $normalized['coverage']['coveredRanges'])
                || !self::ranges_match($coverage['missingRanges'] ?? null, $normalized['coverage']['missingRanges'])) {
            self::invalid();
        }
        return $normalized;
    }

    /** Recompute coverage for a trusted candidate while validating its corrected segments. */
    public static function revise_segments(array $draft, mixed $segments): array {
        if (!is_array($segments) || !array_is_list($segments) || count($segments) > 256) {
            self::invalid();
        }
        $range = $draft['requestedRange'];
        $validated = $covered = $missing = [];
        $cursor = $range['startMs'];
        $textbytes = 0;
        foreach ($segments as $segment) {
            if (!is_array($segment) || !is_int($start = $segment['startMs'] ?? null) || !is_int($end = $segment['endMs'] ?? null)
                    || $start < $cursor || $end <= $start || $end > $range['endMs']) {
                self::invalid();
            }
            $text = self::plain_text($segment['text'] ?? null, 4000);
            $textbytes += strlen($text);
            if ($textbytes > 48000) {
                self::invalid();
            }
            $language = $segment['language'] ?? null;
            if (!is_string($language) || !preg_match('/\A[a-z]{2,3}\z/', $language)) {
                self::invalid();
            }
            $entry = ['startMs' => $start, 'endMs' => $end, 'text' => $text, 'language' => $language];
            if (array_key_exists('speaker', $segment)) {
                $entry['speaker'] = self::plain_text($segment['speaker'], 120);
            }
            if (array_key_exists('confidence', $segment)) {
                $confidence = $segment['confidence'];
                if ((!is_int($confidence) && !is_float($confidence)) || !is_finite((float) $confidence)
                        || $confidence < 0 || $confidence > 1) {
                    self::invalid();
                }
                $entry['confidence'] = $confidence;
            }
            $validated[] = $entry;
            if ($start > $cursor) {
                $missing[] = ['startMs' => $cursor, 'endMs' => $start];
            }
            $last = array_key_last($covered);
            if ($last !== null && $covered[$last]['endMs'] === $start) {
                $covered[$last]['endMs'] = $end;
            } else {
                $covered[] = ['startMs' => $start, 'endMs' => $end];
            }
            $cursor = $end;
        }
        if ($cursor < $range['endMs']) {
            $missing[] = ['startMs' => $cursor, 'endMs' => $range['endMs']];
        }
        return (!empty($draft['localmedia']) ? ['localmedia' => true] : []) +
            ['kind' => 'transcript_candidate', 'sourceRevisionId' => $draft['sourceRevisionId'],
            'fingerprint' => $draft['fingerprint'], 'durationMs' => $draft['durationMs'], 'requestedRange' => $range,
            'coverage' => ['coveredRanges' => $covered, 'missingRanges' => $missing], 'segments' => $validated];
    }

    /** @return bool Whether both lists contain identical integer endpoints in chronological order. */
    private static function ranges_match(mixed $actual, array $expected): bool {
        if (!is_array($actual) || !array_is_list($actual) || count($actual) !== count($expected)) {
            return false;
        }
        foreach ($expected as $index => $item) {
            if (!is_array($actual[$index]) || ($actual[$index]['startMs'] ?? null) !== $item['startMs']
                    || ($actual[$index]['endMs'] ?? null) !== $item['endMs']) {
                return false;
            }
        }
        return true;
    }

    /** @return string Bounded UTF-8 evidence text without storage-incompatible characters. */
    private static function plain_text(mixed $text, int $limit): string {
        if (!is_string($text) || trim($text) === '' || strlen($text) > $limit || !mb_check_encoding($text, 'UTF-8')
                || str_contains($text, "\0")) {
            self::invalid();
        }
        return $text;
    }

    private static function invalid(): never {
        throw new moodle_exception('processinginvalid', 'local_rayeshcore');
    }
}
