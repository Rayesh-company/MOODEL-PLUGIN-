<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\transcript_editor;

define('NO_DEBUG_DISPLAY', true);
require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/filelib.php');

$courseid = required_param('id', PARAM_INT);
$revisionid = required_param('revision', PARAM_INT);
require_login(get_course($courseid), false);
$review = transcript_editor::read($courseid, $revisionid);
\core\session\manager::write_close();
// Keep native byte ranges and require a fresh authorized request after any withdrawal.
header('Cache-Control: private, no-store');
header('Content-Disposition: inline');
header('X-Content-Type-Options: nosniff');
$file = $review['recording']['file'];
readfile_accel($file, $file->get_mimetype(), true);
