<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use core\hook\navigation\secondary_extend;
use moodle_url;
use navigation_node;

/**
 * Registers the Rayesh Studio course navigation entry.
 */
final class hook_callbacks {
    /**
     * Adds Studio for an authorized actor in a course.
     *
     * @param secondary_extend $hook Secondary navigation hook.
     */
    public static function secondary_extend(secondary_extend $hook): void {
        global $PAGE;

        $context = $PAGE->context;
        if (get_config('local_rayeshcore', 'moodleplusonly')) {
            return;
        }
        if ($context->contextlevel !== CONTEXT_COURSE || (int) $context->instanceid === (int) SITEID) {
            return;
        }

        if (has_capability('local/rayeshcore:usestudio', $context)) {
            $hook->get_secondaryview()->add(
                get_string('pluginname', 'local_rayeshcore'),
                new moodle_url('/local/rayeshcore/studio.php', ['id' => $context->instanceid]),
                navigation_node::TYPE_CUSTOM,
                null,
                'local_rayeshcore',
            );
        }
        if (assessment_reports::has_course_link($PAGE->course)) {
            $hook->get_secondaryview()->add(
                get_string('assessmentreports', 'local_rayeshcore'),
                new moodle_url('/local/rayeshcore/reports.php', ['id' => $context->instanceid]),
                navigation_node::TYPE_CUSTOM,
                null,
                'local_rayeshcore_reports',
            );
        }
    }
}
