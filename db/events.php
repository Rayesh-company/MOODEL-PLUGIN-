<?php
// This file is part of Moodle - https://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        'eventname' => \mod_quiz\event\attempt_reviewed::class,
        'callback' => \local_aiquizgen\moodle_plus_quiz_review::class . '::native_reviewed',
    ],
    [
        'eventname' => \core\event\course_module_deleted::class,
        'callback' => \local_aiquizgen\moodle_plus_quiz_review::class . '::module_deleted',
    ],
    [
        'eventname' => \core\event\course_deleted::class,
        'callback' => \local_aiquizgen\moodle_plus_quiz_review::class . '::course_deleted',
    ],
    [
        'eventname' => \core\event\user_deleted::class,
        'callback' => \local_aiquizgen\moodle_plus_quiz_review::class . '::user_deleted',
    ],
    [
        'eventname' => '\core\event\course_module_deleted',
        'callback' => '\local_aiquizgen\learning_observers::module_deleted',
    ],
    [
        'eventname' => '\core\event\course_deleted',
        'callback' => '\local_aiquizgen\learning_observers::course_deleted',
    ],
];
