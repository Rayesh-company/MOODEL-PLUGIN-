<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/rayeshassistant/backup/moodle2/backup_rayeshassistant_stepslib.php');

/** Adds Assistant configuration to native Moodle backups. */
class backup_rayeshassistant_activity_task extends backup_activity_task {
    protected function define_my_settings(): void {
    }

    protected function define_my_steps(): void {
        $this->add_step(new backup_rayeshassistant_activity_structure_step('rayeshassistant_structure', 'rayeshassistant.xml'));
    }

    public static function encode_content_links($content): string {
        global $CFG;

        $prefix = preg_quote($CFG->wwwroot . '/mod/rayeshassistant/view.php?id=', '~');
        return preg_replace('~' . $prefix . '([0-9]+)~', '$@RAYESHASSISTANTVIEWBYID*$1@$', $content);
    }
}
