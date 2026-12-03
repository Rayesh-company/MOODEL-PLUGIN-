<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/rayeshassistant/backup/moodle2/restore_rayeshassistant_stepslib.php');

/** Restores configuration into a new native Assistant with no active scope or conversations. */
class restore_rayeshassistant_activity_task extends restore_activity_task {
    protected function define_my_settings(): void {
    }

    protected function define_my_steps(): void {
        $this->add_step(new restore_rayeshassistant_activity_structure_step('rayeshassistant_structure', 'rayeshassistant.xml'));
    }

    public static function define_decode_contents(): array {
        return [new restore_decode_content('rayeshassistant', ['intro'], 'rayeshassistant')];
    }

    public static function define_decode_rules(): array {
        return [new restore_decode_rule('RAYESHASSISTANTVIEWBYID', '/mod/rayeshassistant/view.php?id=$1', 'course_module')];
    }

    public static function define_restore_log_rules(): array {
        return [];
    }

    public static function define_restore_log_rules_for_course(): array {
        return [];
    }
}
