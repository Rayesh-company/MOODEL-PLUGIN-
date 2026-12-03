<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use context_course;
use moodle_exception;

/**
 * Checks the effective Moodle access of a Studio actor.
 */
final class studio_access {
    /**
     * Checks course access and the Studio capability.
     *
     * @param int $courseid Moodle course ID.
     * @return context_course
     */
    public static function require_course(int $courseid): context_course {
        $context = context_course::instance($courseid);
        if ($courseid === (int) SITEID || (!is_enrolled($context, null, '', true) && !is_viewing($context))) {
            throw new moodle_exception('studiounavailable', 'local_rayeshcore');
        }
        require_capability('local/rayeshcore:usestudio', $context);
        return $context;
    }
}
