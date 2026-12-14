<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

use local_aiquizgen\moodle_plus_access;
use local_aiquizgen\moodle_plus_exports;
use local_aiquizgen\moodle_plus_outputs;

define('AJAX_SCRIPT', true);
define('NO_DEBUG_DISPLAY', true);
require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/mod/resource/lib.php');
require_once($CFG->dirroot . '/mod/page/lib.php');
require_once($CFG->libdir . '/filelib.php');
require_once($CFG->libdir . '/resourcelib.php');

/** Return an export response without caching it. */
function local_aiquizgen_export_response(int $status, array $data = []): never {
    \core\session\manager::write_close();
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode((object) $data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    exit;
}

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$courseid = optional_param('courseid', 0, PARAM_INT);
$access = moodle_plus_access::authorize($courseid, 'course');
if ($access !== 204) {
    local_aiquizgen_export_response($access);
}
if (!moodle_plus_exports::can_stage($courseid, 'resource') && !moodle_plus_exports::can_stage($courseid, 'page')) {
    local_aiquizgen_export_response(403);
}
$action = optional_param('action', '', PARAM_ALPHA);
if (!in_array($action, ['options', 'stage', 'release'], true)) {
    local_aiquizgen_export_response(404);
}
$method = $action === 'options' ? 'GET' : 'POST';
if ($_SERVER['REQUEST_METHOD'] !== $method) {
    header('Allow: ' . $method);
    local_aiquizgen_export_response(405);
}
if ($method === 'POST' && !confirm_sesskey()) {
    local_aiquizgen_export_response(403);
}
$notebook = optional_param('notebook', '', PARAM_RAW);
$outputid = optional_param('outputid', 0, PARAM_INT);
if ($outputid < 1 || !preg_match('/\Anotebook:[a-zA-Z0-9_-]{1,112}\z/', $notebook)) {
    local_aiquizgen_export_response(400);
}
$course = get_course($courseid);
$exports = new moodle_plus_exports($course);
$output = (new moodle_plus_outputs($course))->read($notebook, $outputid);
if (!$output) {
    local_aiquizgen_export_response(404);
}
$module = $exports->module($output);
if (!moodle_plus_exports::can_stage($courseid, $module)) {
    local_aiquizgen_export_response(403);
}
if ($action === 'options') {
    local_aiquizgen_export_response(200, $exports->options($outputid) + ['sesskey' => sesskey(), 'module' => $module]);
}
if (optional_param('format', 'resource', PARAM_ALPHA) !== $module) {
    local_aiquizgen_export_response(409);
}
if ($action === 'stage') {
    $name = trim(optional_param('name', '', PARAM_TEXT));
    $sectionid = optional_param('sectionid', 0, PARAM_INT);
    if ($name === '' || \core_text::strlen($name) > 255 || $sectionid < 1) {
        local_aiquizgen_export_response(400);
    }
    $result = $exports->stage($notebook, $outputid, $sectionid, $name, $module);
} else {
    $language = optional_param('language', 'en', PARAM_ALPHA);
    if (!in_array($language, ['fa', 'en', 'ar'], true)) {
        local_aiquizgen_export_response(400);
    }
    $result = $exports->release($notebook, $outputid, $module, optional_param('evidence', false, PARAM_BOOL), $language);
}
$status = $result['status'];
unset($result['status']);
local_aiquizgen_export_response($status, $result);
