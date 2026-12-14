<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

use local_aiquizgen\moodle_plus_access;

require_once(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);
$PAGE->set_url('/local/aiquizgen/moodleplus.php', ['id' => $id]);
header('Cache-Control: no-store');

if (!moodle_plus_access::is_enabled_for($id)) {
    http_response_code(404);
    exit;
}
$course = get_course($id);
require_login($course, false);
if (!moodle_plus_access::is_operator(context_course::instance($id))) {
    http_response_code(403);
    echo get_string('moodleplusaccessdenied', 'local_aiquizgen');
    exit;
}

redirect(new moodle_url($CFG->wwwroot . "/moodle-plus/courses/{$id}/notebooks"));
