<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

use local_aiquizgen\moodle_plus_access;
use local_aiquizgen\moodle_plus_quizzes;
use local_aiquizgen\moodle_plus_quiz_publication;

define('AJAX_SCRIPT', true);
define('NO_DEBUG_DISPLAY', true);
require_once(__DIR__ . '/../../config.php');

function local_aiquizgen_quiz_response(int $status, array $data = []): never {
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
    local_aiquizgen_quiz_response($access);
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    local_aiquizgen_quiz_response(405);
}
$secret = $CFG->local_aiquizgen_gateway_secret ?? '';
if (!is_string($secret) || strlen($secret) < 32 || !hash_equals($secret, $_SERVER['HTTP_X_MOODLE_PLUS_SECRET'] ?? '')) {
    local_aiquizgen_quiz_response(403);
}
$raw = file_get_contents('php://input', false, null, 0, 1048577);
if (!$raw || strlen($raw) > 1048576) {
    local_aiquizgen_quiz_response(413);
}
$data = json_decode($raw, true);
$notebook = $data['notebook'] ?? null;
if (!is_string($notebook) || !preg_match('/\Anotebook:[a-zA-Z0-9_-]{1,112}\z/', $notebook)) {
    local_aiquizgen_quiz_response(400);
}
if (!is_string($data['sesskey'] ?? null) || !confirm_sesskey($data['sesskey'])) {
    local_aiquizgen_quiz_response(403);
}
$course = get_course($courseid);
$service = new moodle_plus_quizzes($course);
$action = optional_param('action', '', PARAM_ALPHA);
$id = $data['id'] ?? 0;
$revision = $data['revision'] ?? 0;
$key = $data['key'] ?? '';
try {
    switch ($action) {
        case 'list':
            local_aiquizgen_quiz_response(200, ['drafts' => $service->list($notebook)]);
        case 'find':
        case 'create':
            if (!is_string($key) || !preg_match('/\A[0-9a-f-]{36}\z/', $key)) {
                local_aiquizgen_quiz_response(400);
            }
            $row = $action === 'find' ? $service->find($notebook, $key) : $service->create($notebook, $data);
            local_aiquizgen_quiz_response($row ? 200 : 404, $row ? ['draft' => $service::describe($row)] : []);
        case 'read':
        case 'edit':
        case 'approve':
        case 'options':
        case 'stage':
        case 'publish':
            if (!is_int($id) || $id < 1 || !is_int($revision)) {
                local_aiquizgen_quiz_response(400);
            }
            if ($action === 'edit' || $action === 'approve') {
                $questions = $data['questions'] ?? null;
                if ($action === 'edit' && !is_array($questions)) {
                    local_aiquizgen_quiz_response(400);
                }
                $result = $service->review($notebook, $id, $revision, $action === 'edit' ? $questions : null);
                local_aiquizgen_quiz_response($result['status'], $result);
            }
            $row = $service->get($notebook, $id);
            if (!$row) {
                local_aiquizgen_quiz_response(404);
            }
            if ($action === 'read') {
                local_aiquizgen_quiz_response(200, ['draft' => $service::describe($row)]);
            }
            $publication = new moodle_plus_quiz_publication($course);
            $result = $action === 'options' ? $publication->options($row)
                : $publication->publish($notebook, $id, $revision, $data['settings'] ?? [], $action === 'publish');
            local_aiquizgen_quiz_response($result['status'], $result);
        default:
            local_aiquizgen_quiz_response(404);
    }
} catch (\InvalidArgumentException $exception) {
    local_aiquizgen_quiz_response(422, ['field' => $exception->getMessage()]);
} catch (\dml_exception $exception) {
    if (in_array($action, ['stage', 'publish'], true)) {
        local_aiquizgen_quiz_response(500, ['errorcode' => 'quizpublicationfailed']);
    }
    throw $exception;
}
