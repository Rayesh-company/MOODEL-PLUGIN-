<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace mod_mpassistant\event;

/** Record the native activity visit in Moodle's configured logstore. */
final class course_module_viewed extends \core\event\course_module_viewed {
    protected function init(): void {
        $this->data['crud'] = 'r';
        $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
        $this->data['objecttable'] = 'mpassistant';
    }

    public static function get_objectid_mapping(): array {
        return ['db' => 'mpassistant', 'restore' => 'mpassistant'];
    }
}
