<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License v3 or later.

namespace local_aiquizgen;

/** Share the tour with the notebook without exposing account identifiers. */
final class guide {
    public static function account(): string {
        global $USER, $CFG;
        return substr(hash('sha256', $CFG->wwwroot . ':mp-tour:' . $USER->id . ':' . $USER->timecreated), 0, 24);
    }

    public static function script(string $mode, bool $auto = true): string {
        global $CFG;
        return \html_writer::tag('script', '', [
            'type' => 'module',
            'src' => $CFG->wwwroot . '/local/aiquizgen/study/guide.js?v=2',
            'data-mp-mode' => $mode,
            'data-mp-account' => self::account(),
            'data-mp-auto' => (int)$auto,
        ]);
    }

    public static function label(): string {
        return match (substr(current_language(), 0, 2)) {
            'fa' => 'راهنمای تصویری مودل پلاس',
            'ar' => 'دليل مودل بلس المصوّر',
            default => 'Moodle Plus visual guide',
        };
    }
}
