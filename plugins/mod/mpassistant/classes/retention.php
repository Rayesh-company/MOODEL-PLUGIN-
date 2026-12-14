<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace mod_mpassistant;

use DateTimeImmutable;
use DateTimeZone;
use stdClass;

/** Calculate and snapshot the retention deadline announced for a new conversation turn. */
final class retention {
    public const DEFAULT_GRACE_DAYS = 90;

    public static function for_activity(stdClass $course, stdClass $instance, ?int $now = null): array {
        $grace = get_config('mod_mpassistant', 'termgracedays');
        return self::calculate(
            (int)$course->startdate,
            (int)$course->enddate,
            (string)get_config('mod_mpassistant', 'institutiontermend'),
            $grace === false || $grace === '' ? self::DEFAULT_GRACE_DAYS : max(0, (int)$grace),
            (int)$instance->retentiondays,
            $now ?? time(),
            \core_date::get_server_timezone_object(),
        );
    }

    /** The institutional date includes its entire last calendar day in the Moodle site timezone. */
    public static function institution_end(string $date, DateTimeZone $timezone): ?int {
        if (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts)
                || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
            return null;
        }
        return (new DateTimeImmutable($date, $timezone))->modify('+1 day')->getTimestamp();
    }

    /** Prefer the course boundary, then the site boundary. Leave the existing short policy until a date is usable. */
    public static function calculate(
        int $start, int $end, string $fallback, int $grace, int $legacydays, int $now, DateTimeZone $timezone
    ): array {
        $termends = [
            'course' => $end > $start ? $end : null,
            'institution' => self::institution_end($fallback, $timezone),
        ];
        foreach ($termends as $source => $boundary) {
            if ($boundary === null) {
                continue;
            }
            $expiry = (new DateTimeImmutable('@' . $boundary))->setTimezone($timezone)
                ->modify('+' . $grace . ' days')->getTimestamp();
            if ($expiry > $now) {
                return ['expiresat' => $expiry, 'source' => $source, 'days' => $grace];
            }
        }
        return ['expiresat' => $now + $legacydays * DAYSECS, 'source' => 'legacy', 'days' => $legacydays];
    }
}
