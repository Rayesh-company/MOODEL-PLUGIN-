<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use core\event\base;

/** Rechecks affected sources when native Moodle activity or section state changes. */
final class source_observer {
    public static function module_changed(base $event): void {
        $kind = $event->other['modulename'] ?? '';
        if ($kind === 'resource') {
            source_lifecycle::reconcile_course((int) $event->courseid, (int) $event->objectid);
        } else if ($kind === 'subsection') {
            self::course_changed($event);
        }
    }

    public static function course_changed(base $event): void {
        if ($event->courseid) {
            source_lifecycle::reconcile_course((int) $event->courseid);
        }
    }
}
