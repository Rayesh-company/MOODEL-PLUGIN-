<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig && is_siteadmin()) {
    $settings->add(new \mod_mpassistant\admin\setting_term_end(
        'mod_mpassistant/institutiontermend',
        get_string('institutiontermend', 'mod_mpassistant'),
        get_string('institutiontermend_desc', 'mod_mpassistant'),
        '',
        PARAM_RAW_TRIMMED,
    ));
    $settings->add(new admin_setting_configtext(
        'mod_mpassistant/termgracedays',
        get_string('termgracedays', 'mod_mpassistant'),
        get_string('termgracedays_desc', 'mod_mpassistant'),
        \mod_mpassistant\retention::DEFAULT_GRACE_DAYS,
        '/\A[0-9]{1,4}\z/',
    ));
}
