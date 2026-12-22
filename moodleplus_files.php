<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

use local_aiquizgen\moodle_plus_access;
use local_aiquizgen\moodle_plus_files;

define('AJAX_SCRIPT', true);
define('NO_DEBUG_DISPLAY', true);
require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/filelib.php');

/** Terminate an endpoint response with JSON that cannot be cached. */
function local_aiquizgen_files_response(int $status, array $data = []): never {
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
    local_aiquizgen_files_response($access);
}

$action = optional_param('action', '', PARAM_ALPHA);
$write = in_array($action, ['attach', 'detach'], true);
$method = $write ? 'POST' : 'GET';
if ($_SERVER['REQUEST_METHOD'] !== $method) {
    header('Allow: ' . $method);
    local_aiquizgen_files_response(405);
}
if ($write && !confirm_sesskey()) {
    local_aiquizgen_files_response(403);
}

$notebook = optional_param('notebook', '', PARAM_RAW);
if (($action === 'attach' || $notebook !== '') && !preg_match('/\Anotebook:[a-zA-Z0-9_-]{1,112}\z/', $notebook)) {
    local_aiquizgen_files_response(400);
}
$files = new moodle_plus_files(get_course($courseid));
$id = optional_param('id', 0, PARAM_INT);

switch ($action) {
    case 'catalog':
    case 'list':
        $items = $action === 'catalog' ? $files->catalog() : $files->references($notebook);
        $assistant = null;
        if ($action === 'list' && $notebook !== '' && !empty($CFG->local_aiquizgen_gateway_secret)
                && get_config('mod_mpassistant', 'gateway') && course_allowed_module(get_course($courseid), 'mpassistant')
                && has_all_capabilities(['moodle/course:manageactivities', 'mod/mpassistant:addinstance',
                    'mod/mpassistant:configure'], context_course::instance($courseid))) {
            $assistant = (new moodle_url('/course/modedit.php', [
                'course' => $courseid, 'add' => 'mpassistant', 'section' => 0, 'mpbook' => $notebook,
            ]))->out(false);
        }
        $previews = [];
        if ($action === 'list' && $notebook === '' && !\core\session\manager::is_loggedinas()
                && has_capability('moodle/course:viewparticipants', context_course::instance($courseid))) {
            foreach (get_fast_modinfo($courseid)->get_instances_of('mpassistant') as $cm) {
                if ($cm->deletioninprogress || !$cm->uservisible || !$cm->has_view()) {
                    continue;
                }
                $context = context_module::instance($cm->id);
                if (has_all_capabilities(['moodle/course:manageactivities', 'mod/mpassistant:configure',
                        'mod/mpassistant:view'], $context)) {
                    $previews[] = ['name' => $cm->get_formatted_name(['escape' => false]),
                        'url' => (new moodle_url('/mod/mpassistant/preview.php', ['id' => $cm->id]))->out(false)];
                }
            }
        }
        local_aiquizgen_files_response(200, ['files' => $items, 'sesskey' => sesskey(), 'language' => current_language(),
            'assistant' => $assistant, 'previews' => $previews]);
    case 'attach':
        $cmid = optional_param('cmid', 0, PARAM_INT);
        $fileid = optional_param('fileid', 0, PARAM_INT);
        $revision = optional_param('revision', '', PARAM_RAW);
        if ($cmid < 1 || $fileid < 1 || !preg_match('/\A[a-f0-9]{40}\z/', $revision)) {
            local_aiquizgen_files_response(400);
        }
        $file = $files->attach($notebook, $cmid, $fileid, $revision);
        local_aiquizgen_files_response($file ? 200 : 404, $file ? ['file' => $file] : []);
    case 'detach':
        $removed = $files->detach($id);
        local_aiquizgen_files_response($removed ? 200 : 404, ['removed' => $removed]);
    case 'preview':
    case 'download':
        $file = $files->referenced_file($id);
        if (!$file) {
            local_aiquizgen_files_response(404);
        }
        if ($action === 'preview') {
            $preview = moodle_plus_files::text_preview($file);
            local_aiquizgen_files_response($preview === null ? 415 : 200, $preview ?? []);
        }
        $handle = $file->get_content_file_handle();
        if (!is_resource($handle)) {
            local_aiquizgen_files_response(404);
        }
        \core\session\manager::write_close();
        header('Content-Type: application/octet-stream');
        header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($file->get_filename()));
        header('Content-Length: ' . $file->get_filesize());
        fpassthru($handle);
        fclose($handle);
        exit;
    default:
        local_aiquizgen_files_response(404);
}
