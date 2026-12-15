<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace mod_rayeshassistant;

use context;
use context_course;
use context_module;
use local_rayeshcore\course_knowledge;
use moodle_exception;
use stdClass;

/** Configuration and Moodle access for one native Assistant activity. */
final class activity {
    public const MAX_PUBLICATIONS = course_knowledge::MAX_PUBLICATIONS;

    /** @return string[] Locally available teaching modes. */
    public static function modes(): array {
        return ['explain', 'practice', 'hints'];
    }

    /** @return int[] Bounded local retention choices in days, including no history. */
    public static function retention_options(): array {
        return [0, 7, 30];
    }

    /** Require access to the exact native activity and a currently active course enrolment. */
    public static function require_view(int $cmid, bool $preventredirect = false): array {
        global $DB, $USER;

        $cm = get_coursemodule_from_id('rayeshassistant', $cmid, 0, false, MUST_EXIST);
        $course = get_course($cm->course, false);
        require_course_login($course, false, $cm, !$preventredirect, $preventredirect);
        $context = context_module::instance($cmid);
        require_capability('mod/rayeshassistant:view', $context);
        if ($cm->deletioninprogress || $course->id == SITEID || !isloggedin() || isguestuser()
                || !$DB->record_exists('user', ['id' => $USER->id, 'deleted' => 0, 'suspended' => 0])
                || enrol_get_enrolment_end($course->id, $USER->id) === false) {
            throw new moodle_exception('activityunavailable', 'mod_rayeshassistant');
        }
        $instance = $DB->get_record('rayeshassistant', ['id' => $cm->instance, 'course' => $course->id], '*', MUST_EXIST);
        return ['course' => $course, 'cm' => $cm, 'context' => $context, 'instance' => $instance];
    }

    /** Recheck native availability and membership without a cached result or login redirect. */
    public static function refresh_view(int $cmid): ?array {
        global $USER;

        reload_all_capabilities();
        \cache::make('core', 'user_group_groupings')->delete($USER->id);
        $cm = get_coursemodule_from_id('rayeshassistant', $cmid);
        if (!$cm || $cm->deletioninprogress || enrol_get_enrolment_end((int) $cm->course, $USER->id) === false) {
            return null;
        }
        \course_modinfo::clear_instance_cache((int) $cm->course);
        $course = get_course($cm->course, false);
        $current = get_fast_modinfo($course)->get_cms()[$cmid] ?? null;
        if (!$course->visible || !$current || !$current->uservisible || !has_capability('mod/rayeshassistant:view', $current->context)) {
            return null;
        }
        try {
            return self::require_view($cmid, preventredirect: true);
        } catch (moodle_exception) {
            return null;
        }
    }

    /** Check the native activity and independent Assistant configuration permissions. */
    public static function require_configuration(int $courseid, ?context_module $module = null): context {
        $coursecontext = context_course::instance($courseid);
        if ($courseid === (int) SITEID || ($module && (int) $module->get_course_context()->instanceid !== $courseid)) {
            throw new moodle_exception('activityunavailable', 'mod_rayeshassistant');
        }
        $context = $module ?? $coursecontext;
        require_capability('moodle/course:manageactivities', $context);
        if (!$module) {
            require_capability('mod/rayeshassistant:addinstance', $coursecontext);
            if (!course_allowed_module(get_course($courseid), 'rayeshassistant')) {
                throw new moodle_exception('activityunavailable', 'mod_rayeshassistant');
            }
        }
        require_capability('mod/rayeshassistant:configure', $context);
        return $context;
    }

    /** @return int[] Configured publication IDs for an already course-scoped instance. */
    public static function publication_ids(int $instanceid): array {
        global $DB;

        return array_map('intval', $DB->get_fieldset_select('rayeshassistant_source', 'publicationid', 'assistantid = ?',
            [$instanceid], 'publicationid ASC'));
    }

    /** Validate the same settings for native forms and persisted writes. */
    public static function normalize(int $courseid, array $settings): array {
        $title = $settings['name'] ?? null;
        $mode = $settings['mode'] ?? 'explain';
        $retention = $settings['retentiondays'] ?? 0;
        $selected = $settings['sourceids'] ?? [];
        if (!is_string($title) || trim($title) === '' || !mb_check_encoding($title, 'UTF-8')
                || \core_text::strlen(trim($title)) > 255 || preg_match('/[\x00-\x1f\x7f]/', $title)) {
            throw new moodle_exception('invalidtitle', 'mod_rayeshassistant');
        }
        if (!is_string($mode) || !in_array($mode, self::modes(), true)) {
            throw new moodle_exception('invalidmode', 'mod_rayeshassistant');
        }
        if ((!is_int($retention) && (!is_string($retention) || !preg_match('/\A(?:0|7|30)\z/', $retention)))
                || !in_array((int) $retention, self::retention_options(), true)) {
            throw new moodle_exception('invalidretention', 'mod_rayeshassistant');
        }
        if (!is_array($selected) || count($selected) > self::MAX_PUBLICATIONS) {
            throw new moodle_exception('invalidsources', 'mod_rayeshassistant');
        }
        $sourceids = [];
        foreach ($selected as $value) {
            if ((!is_int($value) && (!is_string($value) || !preg_match('/\A[1-9][0-9]{0,15}\z/', $value)))
                    || $value <= 0 || isset($sourceids[(int) $value])) {
                throw new moodle_exception('invalidsources', 'mod_rayeshassistant');
            }
            $sourceids[(int) $value] = (int) $value;
        }
        if ($sourceids && count(course_knowledge::configuration_options($courseid, array_values($sourceids))) !== count($sourceids)) {
            throw new moodle_exception('invalidsources', 'mod_rayeshassistant');
        }
        return ['name' => trim($title), 'mode' => $mode, 'retentiondays' => (int) $retention, 'sourceids' => array_values($sourceids)];
    }
}
