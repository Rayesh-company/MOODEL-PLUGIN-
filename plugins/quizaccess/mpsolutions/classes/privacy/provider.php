<?php
// This file is part of Moodle - https://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace quizaccess_mpsolutions\privacy;

/** The local plugin owns any disclosure records. */
final class provider implements \core_privacy\local\metadata\null_provider {
    public static function get_reason(): string {
        return 'privacy:metadata';
    }
}
