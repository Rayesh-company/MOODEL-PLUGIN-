<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

defined('MOODLE_INTERNAL') || die();
if (get_config('local_rayeshcore', 'moodleplusonly')) {
    return;
}

$ADMIN->add('localplugins', new admin_externalpage(
    'local_rayeshcore_operations',
    get_string('operations', 'local_rayeshcore'),
    new moodle_url('/local/rayeshcore/operations.php'),
    'moodle/site:viewreports',
));

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_rayeshcore', get_string('pluginname', 'local_rayeshcore'));
    $settings->add(new admin_setting_configtext(
        'local_rayeshcore/processing_endpoint',
        get_string('processingendpoint', 'local_rayeshcore'),
        get_string('processingendpointdesc', 'local_rayeshcore'),
        '',
        PARAM_URL,
    ));
    $settings->add(new admin_setting_configpasswordunmask(
        'local_rayeshcore/processing_secret',
        get_string('processingsecret', 'local_rayeshcore'),
        get_string('processingsecretdesc', 'local_rayeshcore'),
        '',
    ));
    $settings->add(new admin_setting_configcheckbox('local_rayeshcore/synthetic_media_enabled',
        get_string('mediaprocessingsetting', 'local_rayeshcore'),
        get_string('mediaprocessingsettingdesc', 'local_rayeshcore'), 0));
    $settings->add(new admin_setting_configtextarea('local_rayeshcore/synthetic_media_hashes',
        get_string('mediahashes', 'local_rayeshcore'), get_string('mediahashesdesc', 'local_rayeshcore'), '', PARAM_RAW_TRIMMED));
    $ADMIN->add('localplugins', $settings);
    $settings->add(new admin_setting_configcheckbox('local_rayeshcore/enablequizgenerator',
        get_string('quizfromfile', 'local_rayeshcore'), get_string('quizgeneratorintegration', 'local_rayeshcore'), 0));
}
