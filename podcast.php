<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License v3 or later.

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/filelib.php');

$id = required_param('id', PARAM_INT);
$cm = get_coursemodule_from_id('resource', $id, 0, false, MUST_EXIST);
$course = get_course($cm->course);
require_login($course, false, $cm, false, true);
$context = context_module::instance($cm->id);
require_capability('mod/resource:view', $context);
if (!\local_aiquizgen\moodle_plus_access::is_enabled_for($course->id) || !get_fast_modinfo($course)->get_cm($id)->uservisible) {
    send_file_not_found();
}
$file = get_file_storage()->get_file($context->id, 'mod_resource', 'content', 0, '/', 'sedaye-jozve-ai-01.mp3');
if (!$file || $file->get_sortorder() != 1 || !in_array($file->get_mimetype(), ['audio/mp3', 'audio/mpeg'], true)) {
    send_file_not_found();
}
\core\session\manager::write_close();
send_stored_file($file, 0, 0, optional_param('download', 0, PARAM_BOOL), ['dontdie' => false]);
