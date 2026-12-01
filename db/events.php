<?php
// This file is part of Moodle - http://moodle.org/
// GNU General Public License, version 3 or later.

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        'eventname' => '\core\event\course_module_deleted',
        'callback' => '\local_aiquizgen\learning_observers::module_deleted',
    ],
    [
        'eventname' => '\core\event\course_deleted',
        'callback' => '\local_aiquizgen\learning_observers::course_deleted',
    ],
];
