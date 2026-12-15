<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

defined('MOODLE_INTERNAL') || die();

if (is_siteadmin() && !\core\session\manager::is_loggedinas()) {
    $ADMIN->add('localplugins', new admin_externalpage('local_aiquizgen_operations',
        get_string('operations_site', 'local_aiquizgen'),
        new moodle_url('/local/aiquizgen/operations.php', ['scope' => 'site']), 'moodle/site:config'));
}

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_aiquizgen', get_string('pluginname', 'local_aiquizgen'));

    $settings->add(new admin_setting_heading(
        'local_aiquizgen/general_heading',
        get_string('settings_general', 'local_aiquizgen'),
        get_string('settings_general_desc', 'local_aiquizgen')
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_aiquizgen/enablecoursetab',
        get_string('enablecoursetab', 'local_aiquizgen'),
        get_string('enablecoursetab_desc', 'local_aiquizgen'),
        1
    ));

    if (is_siteadmin()) {
        $settings->add(new admin_setting_configtext(
            'local_aiquizgen/moodlepluscourseid',
            get_string('moodlepluscourseid', 'local_aiquizgen'),
            get_string('moodlepluscourseid_desc', 'local_aiquizgen'),
            '0',
            PARAM_RAW_TRIMMED
        ));
        $links = [];
        foreach (\local_aiquizgen\moodle_plus_access::configured_course_ids() as $courseid) {
            $url = new moodle_url("/moodle-plus/courses/{$courseid}/settings/models");
            $links[] = html_writer::link($url, get_string('moodleplusmanagecourse', 'local_aiquizgen', $courseid));
        }
        if ($links) {
            $settings->add(new admin_setting_description(
                'local_aiquizgen/moodleplusmanagement',
                get_string('moodleplusmanagement', 'local_aiquizgen'),
                html_writer::alist($links)
            ));
        }
    }

    $settings->add(new admin_setting_configtext(
        'local_aiquizgen/maxquestions',
        get_string('maxquestions', 'local_aiquizgen'),
        get_string('maxquestions_desc', 'local_aiquizgen'),
        30,
        PARAM_INT
    ));

    $settings->add(new admin_setting_heading(
        'local_aiquizgen/avalai_heading',
        get_string('settings_avalai', 'local_aiquizgen'),
        get_string('settings_avalai_desc', 'local_aiquizgen')
    ));

    $settings->add(new admin_setting_configpasswordunmask(
        'local_aiquizgen/avalai_api_key',
        get_string('avalai_api_key', 'local_aiquizgen'),
        get_string('avalai_api_key_desc', 'local_aiquizgen'),
        ''
    ));

    $settings->add(new admin_setting_configtext(
        'local_aiquizgen/avalai_model',
        get_string('avalai_model', 'local_aiquizgen'),
        get_string('avalai_model_desc', 'local_aiquizgen'),
        'gemini-3.8-flash',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_heading(
        'local_aiquizgen/learning_heading',
        get_string('learning_heading', 'local_aiquizgen'), ''
    ));
    foreach (['enabletranscripts', 'enableassistant', 'enablelocalrerank'] as $name) {
        $settings->add(new admin_setting_configcheckbox(
            'local_aiquizgen/' . $name,
            get_string($name, 'local_aiquizgen'),
            get_string($name . '_desc', 'local_aiquizgen'), 0
        ));
    }
    $settings->add(new admin_setting_configtext(
        'local_aiquizgen/lectureworker',
        get_string('lectureworker', 'local_aiquizgen'),
        get_string('lectureworker_desc', 'local_aiquizgen'), '', PARAM_RAW_TRIMMED
    ));

    $ADMIN->add('localplugins', $settings);
}
