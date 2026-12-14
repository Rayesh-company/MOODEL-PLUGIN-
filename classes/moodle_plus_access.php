<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_aiquizgen;

/** Moodle authorization for the course-specific Open Notebook deployments. */
final class moodle_plus_access {
    /**
     * Configured Moodle Plus course IDs.
     *
     * @return int[]
     */
    public static function configured_course_ids(): array {
        $ids = explode(',', (string) get_config('local_aiquizgen', 'moodlepluscourseid'));
        $courseids = [];
        foreach ($ids as $value) {
            $value = trim($value);
            $id = (int) $value;
            if ((string) $id === $value && $id > 0 && $id !== (int) SITEID) {
                $courseids[$id] = $id;
            }
        }
        return array_values($courseids);
    }

    /**
     * Whether the course is assigned to a private Open Notebook instance.
     *
     * @param int $courseid Moodle course ID
     * @return bool
     */
    public static function is_enabled_for(int $courseid): bool {
        return in_array($courseid, self::configured_course_ids(), true);
    }

    /**
     * Whether the current Moodle user is an active operator in this course.
     *
     * @param \context_course $context Moodle course context
     * @return bool
     */
    public static function is_operator(\context_course $context): bool {
        global $USER;

        return isloggedin() && !isguestuser()
            && is_enrolled($context, $USER, '', true)
            && has_capability('local/aiquizgen:view', $context);
    }

    /**
     * Authorize a gateway request using its fixed upstream course and requested scope.
     *
     * @param int $courseid Course ID configured for this upstream
     * @param string $scope Gateway-selected course or administration scope
     * @return int HTTP status for the authorization subrequest
     */
    public static function authorize(int $courseid, string $scope): int {
        global $DB;

        if (!isloggedin() || isguestuser()) {
            return 401;
        }
        if (!self::is_enabled_for($courseid)) {
            return 403;
        }
        $course = $DB->get_record('course', ['id' => $courseid]);
        if (!$course || $course->deletioninprogress) {
            return 403;
        }

        try {
            switch ($scope) {
                case 'administration':
                    if (!is_siteadmin() || \core\session\manager::is_loggedinas()) {
                        return 403;
                    }
                    require_login(null, false, null, false, true);
                    return 204;
                case 'course':
                    if (!self::is_operator(\context_course::instance($courseid))) {
                        return 403;
                    }
                    require_login($course, false, null, false, true);
                    return 204;
                default:
                    return 403;
            }
        } catch (\core\exception\moodle_exception $exception) {
            // Moodle can deny course access even when the enrollment and capability are present.
            return 403;
        }
    }
}
