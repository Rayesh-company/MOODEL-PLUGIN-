<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

defined('MOODLE_INTERNAL') || die();

$observers = [
    [
        'eventname' => \core\event\course_deleted::class,
        'callback' => \local_rayeshcore\restore_links::class . '::course_deleted',
    ],
];
