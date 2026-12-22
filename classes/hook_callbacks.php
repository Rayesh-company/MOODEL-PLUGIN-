<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_aiquizgen;

use core\hook\navigation\secondary_extend;
use navigation_node;
use moodle_url;
use context_course;

/**
 * Hook callbacks for local_aiquizgen.
 */
class hook_callbacks {

    /**
     * Adds the course workspace to the secondary navigation.
     *
     * @param secondary_extend $hook
     */
    public static function secondary_extend(secondary_extend $hook): void {
        global $PAGE;

        $context = $PAGE->context ?? null;
        if (!$context instanceof context_course || $context->instanceid == SITEID
                || get_config('local_aiquizgen', 'enablecoursetab') === '0') {
            return;
        }

        $courseid = $context->instanceid;
        if (moodle_plus_access::is_enabled_for($courseid)) {
            if (!moodle_plus_access::is_operator($context)) {
                global $USER;
                if (isloggedin() && !isguestuser() && is_enrolled($context, $USER, '', true)) {
                    $secondary = $hook->get_secondaryview();
                    if (!$secondary->get('local_aiquizgen_guide')) {
                        $secondary->add(guide::label(), new moodle_url('/local/aiquizgen/guide.php', ['id' => $courseid]),
                            navigation_node::TYPE_CUSTOM, null, 'local_aiquizgen_guide');
                    }
                }
                return;
            }
            $url = new moodle_url('/local/aiquizgen/moodleplus.php', ['id' => $courseid]);
            $label = get_string('pluginname', 'local_aiquizgen');
        } else {
            if (!legacy_workflow::available() || !has_capability('local/aiquizgen:generate', $context)) {
                return;
            }
            $url = new moodle_url('/local/aiquizgen/view.php', ['id' => $courseid]);
            $label = get_string('legacyquizgenerator', 'local_aiquizgen');
        }

        $secondary = $hook->get_secondaryview();
        if (!$secondary->get('local_aiquizgen') && !$secondary->get('local_aiquizgen_tab')) {
            $secondary->add($label, $url, navigation_node::TYPE_CUSTOM, null, 'local_aiquizgen_tab');
        }
        if (moodle_plus_operations::can_view_course($context) && !$secondary->get('local_aiquizgen_reports')) {
            $secondary->add(get_string('operations_course', 'local_aiquizgen'),
                new moodle_url('/local/aiquizgen/operations.php', ['courseid' => $courseid]),
                navigation_node::TYPE_CUSTOM, null, 'local_aiquizgen_reports');
        }
    }
}
