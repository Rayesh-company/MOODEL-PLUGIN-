<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use moodle_exception;
use stored_file;

/** Resolves the exact native recording and checks its bounded local transcription format. */
final class media_source {
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const MAX_SECONDS = 60;
    private const SAMPLE_RATE = 16000;
    private const FRAME_BYTES = 2;

    /**
     * Rechecks the recording immediately before an authorized copy and fences Rayesh withdrawal until it finishes.
     *
     * @param int $courseid current Moodle course
     * @param int $sourceid exact Source Revision
     * @param callable $consume operation receiving the validated File and duration
     * @return mixed operation result
     */
    public static function with_recording(int $courseid, int $sourceid, callable $consume): mixed {
        return source_lifecycle::with_lock($sourceid, static fn() => $consume(self::resolve($courseid, $sourceid)));
    }

    /**
     * Read a currently eligible recording through Moodle's native access checks.
     *
     * @param int $courseid current Moodle course
     * @param int $sourceid exact Source Revision
     * @return array{file:stored_file,durationms:int,size:int,fingerprint:string}
     */
    public static function resolve(int $courseid, int $sourceid): array {
        $context = studio_access::require_course($courseid);
        require_capability('local/rayeshcore:manageartifacts', $context);
        return self::resolve_for_review($courseid, $sourceid);
    }

    /** Resolve exact audio for teachers, delegated reviewers and releasers with live native source access. */
    public static function resolve_for_review(int $courseid, int $sourceid): array {
        global $DB;

        $context = studio_access::require_course($courseid);
        if (!has_any_capability(['local/rayeshcore:approve', 'local/rayeshcore:release'], $context)) {
            require_capability('local/rayeshcore:manageartifacts', $context);
        }
        $file = source_registry::resolve($courseid, $sourceid);
        $size = (int) $file->get_filesize();
        if ($file->get_mimetype() !== 'audio/wav' || $size < 44 || $size > self::MAX_BYTES) {
            throw new moodle_exception('mediaunsupported', 'local_rayeshcore');
        }
        $handle = $file->get_content_file_handle();
        if (!is_resource($handle)) {
            throw new moodle_exception('sourceunavailable', 'local_rayeshcore');
        }
        try {
            return ['file' => $file, 'durationms' => self::duration_ms($handle, $size), 'size' => $size,
                'fingerprint' => $DB->get_field('local_rayeshcore_source_revs', 'fingerprint',
                    ['id' => $sourceid, 'courseid' => $courseid], MUST_EXIST)];
        } finally {
            fclose($handle);
        }
    }

    /**
     * Read the canonical PCM header, excluding ancillary metadata from the transfer route.
     *
     * @param resource $handle seekable native file
     * @param int $size confirmed file bytes
     * @return int duration in whole milliseconds, rounded up to cover the last sample
     */
    private static function duration_ms($handle, int $size): int {
        $header = fread($handle, 44);
        if (strlen($header) !== 44 || substr($header, 0, 4) !== 'RIFF' || substr($header, 8, 8) !== 'WAVEfmt '
                || substr($header, 36, 4) !== 'data' || unpack('Vsize', $header, 4)['size'] !== $size - 8
                || unpack('Vsize', $header, 16)['size'] !== 16) {
            throw new moodle_exception('mediaunsupported', 'local_rayeshcore');
        }
        $format = unpack('vencoding/vchannels/Vrate/Vbyterate/vframe/vbits', $header, 20);
        $databytes = unpack('Vsize', $header, 40)['size'];
        $bytespersecond = self::SAMPLE_RATE * self::FRAME_BYTES;
        if ($databytes !== $size - 44 || $format !== ['encoding' => 1, 'channels' => 1, 'rate' => self::SAMPLE_RATE,
                'byterate' => $bytespersecond, 'frame' => self::FRAME_BYTES, 'bits' => 16]
                || !$databytes || $databytes % self::FRAME_BYTES !== 0 || $databytes > self::MAX_SECONDS * $bytespersecond) {
            throw new moodle_exception('mediaunsupported', 'local_rayeshcore');
        }
        return intdiv($databytes * 1000 + $bytespersecond - 1, $bytespersecond);
    }
}
