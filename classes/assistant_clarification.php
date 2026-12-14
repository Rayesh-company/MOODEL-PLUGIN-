<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_aiquizgen;

/** Allows a teaching response to choose a clarification without supplying its wording. */
final class assistant_clarification {
    public const OPTIONS = ['topic', 'example', 'comparison', 'details'];

    /** Convert unknown options and older free-form clarifications to a general request for details. */
    public static function normalize(mixed $value): string {
        $option = is_string($value) ? trim($value) : '';
        if ($option === '') {
            return '';
        }
        return in_array($option, self::OPTIONS, true) ? $option : 'details';
    }
}
