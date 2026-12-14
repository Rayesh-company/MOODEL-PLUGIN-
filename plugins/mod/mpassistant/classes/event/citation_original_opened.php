<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace mod_mpassistant\event;

/** Moodle activity-scoped engagement event without conversation or source contents. */
final class citation_original_opened extends \core\event\base {
    protected function init(): void {
        $this->data['crud'] = 'r';
        $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
        $this->data['objecttable'] = 'mpassistant';
    }

    public static function get_name(): string {
        return get_string('eventcitationoriginalopened', 'mod_mpassistant');
    }

    public function get_description(): string {
        return "User {$this->userid} requested the original cited source for course module {$this->contextinstanceid}.";
    }

    public static function get_objectid_mapping(): array {
        return ['db' => 'mpassistant', 'restore' => 'mpassistant'];
    }
}
