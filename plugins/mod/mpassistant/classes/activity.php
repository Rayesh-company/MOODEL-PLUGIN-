<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace mod_mpassistant;

use context;
use context_course;
use context_module;
use moodle_exception;
use stdClass;

/** Configuration and Moodle access for one native Assistant activity. */
final class activity {

    public static function is_staff(\context_module $context, ?int $userid = null): bool {
        return has_capability('mod/mpassistant:configure', $context, $userid) || has_capability('mod/quiz:grade', $context, $userid);
    }

    /** Require access to the exact native activity and a currently active course enrolment. */
    public static function require_view(int $cmid, bool $preventredirect = false): array {
        global $DB, $USER;

        $cm = get_coursemodule_from_id('mpassistant', $cmid, 0, false, MUST_EXIST);
        $course = get_course($cm->course, false);
        require_course_login($course, false, $cm, !$preventredirect, $preventredirect);
        $context = context_module::instance($cmid);
        require_capability('mod/mpassistant:view', $context);
        if ($cm->deletioninprogress || $course->id == SITEID || !isloggedin() || isguestuser()
                || !$DB->record_exists('user', ['id' => $USER->id, 'deleted' => 0, 'suspended' => 0])
                || enrol_get_enrolment_end($course->id, $USER->id) === false) {
            throw new moodle_exception('activityunavailable', 'mod_mpassistant');
        }
        $instance = $DB->get_record('mpassistant', ['id' => $cm->instance, 'course' => $course->id], '*', MUST_EXIST);
        return ['course' => $course, 'cm' => $cm, 'context' => $context, 'instance' => $instance];
    }

    /** Recheck native availability and membership without a cached result or login redirect. */
    public static function refresh_view(int $cmid, ?preview $preview = null): ?array {
        global $USER;

        reload_all_capabilities();
        $groupcache = \cache::make('core', 'user_group_groupings');
        $groupcache->delete($USER->id);
        if ($preview) {
            $groupcache->delete($preview->learnerid);
        }
        $cm = get_coursemodule_from_id('mpassistant', $cmid);
        if (!$cm || $cm->deletioninprogress || enrol_get_enrolment_end((int) $cm->course, $USER->id) === false) {
            return null;
        }
        \course_modinfo::clear_instance_cache((int) $cm->course);
        $course = get_course($cm->course, false);
        $current = get_fast_modinfo($course)->get_cms()[$cmid] ?? null;
        if (!$course->visible || !$current || !$current->uservisible || !has_capability('mod/mpassistant:view', $current->context)) {
            return null;
        }
        try {
            $access = self::require_view($cmid, preventredirect: true);
            if ($preview) {
                $access['preview'] = preview::load($access, $preview->token);
            }
            return $access;
        } catch (moodle_exception) {
            return null;
        }
    }

    /** Check the native activity and independent Assistant configuration permissions. */
    public static function require_configuration(int $courseid, ?context_module $module = null): context {
        $coursecontext = context_course::instance($courseid);
        if ($courseid === (int) SITEID || ($module && (int) $module->get_course_context()->instanceid !== $courseid)) {
            throw new moodle_exception('activityunavailable', 'mod_mpassistant');
        }
        if (!\local_aiquizgen\moodle_plus_access::is_enabled_for($courseid)
                || !\local_aiquizgen\moodle_plus_access::is_operator($coursecontext)) {
            throw new moodle_exception('activityunavailable', 'mod_mpassistant');
        }
        $context = $module ?? $coursecontext;
        require_capability('moodle/course:manageactivities', $context);
        if (!$module) {
            require_capability('mod/mpassistant:addinstance', $coursecontext);
            if (!course_allowed_module(get_course($courseid), 'mpassistant')) {
                throw new moodle_exception('activityunavailable', 'mod_mpassistant');
            }
        }
        require_capability('mod/mpassistant:configure', $context);
        return $context;
    }
}
