<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace mod_mpassistant\admin;

use mod_mpassistant\retention;

/** Validate the optional institutional academic-term date in Moodle administration. */
final class setting_term_end extends \admin_setting_configtext {
    public function validate($data) {
        if ($data === '' || retention::institution_end((string)$data, \core_date::get_server_timezone_object()) !== null) {
            return true;
        }
        return get_string('termendinvalid', 'mod_mpassistant');
    }
}
