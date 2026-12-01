<?php
// This file is part of Moodle - http://moodle.org/
// GNU General Public License, version 3 or later.

namespace local_aiquizgen;

defined('MOODLE_INTERNAL') || die();

final class learning_observers {
    public static function module_deleted(\core\event\course_module_deleted $event): void {
        global $DB;
        $DB->delete_records(learning_sources::TABLE, ['cmid' => $event->objectid]);
    }

    public static function course_deleted(\core\event\course_deleted $event): void {
        global $DB;
        $DB->delete_records(learning_sources::TABLE, ['courseid' => $event->objectid]);
    }
}
