<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

defined('MOODLE_INTERNAL') || die();

$plugin->component = 'mod_rayeshassistant';
$plugin->version = 2026121007;
$plugin->requires = 2026100500;
$plugin->maturity = MATURITY_ALPHA;
$plugin->release = '0.1.0';
$plugin->dependencies = ['local_aiquizgen' => 2026121000, 'local_rayeshcore' => 2026121003];
