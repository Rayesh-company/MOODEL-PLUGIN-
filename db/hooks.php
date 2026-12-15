<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

defined('MOODLE_INTERNAL') || die();

$callbacks = [
    [
        'hook' => \core\hook\output\after_standard_main_region_html_generation::class,
        'callback' => \local_aiquizgen\moodle_plus_quiz_review::class . '::quiz_links',
    ],
    [
        'hook' => \core\hook\output\before_standard_head_html_generation::class,
        'callback' => \local_aiquizgen\study_display::class . '::load',
    ],
    [
        'hook' => \core\hook\navigation\secondary_extend::class,
        'callback' => \local_aiquizgen\hook_callbacks::class . '::secondary_extend',
        'priority' => 500,
    ],
    [
        'hook' => \core\hook\navigation\secondary_extend::class,
        'callback' => \local_aiquizgen\learning_navigation::class . '::extend',
        'priority' => 490,
    ],
];
