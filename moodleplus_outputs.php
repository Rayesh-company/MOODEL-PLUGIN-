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

/** Close the Moodle session and return a non-cacheable JSON response. */
function local_aiquizgen_output_response(int $status, array $data = []): never {
    \core\session\manager::write_close();
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode((object) $data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    exit;
}

/** Parse the server-supplied list of source revisions and exact PDF selections. */
function local_aiquizgen_output_proof(mixed $proof): array {
    if (!is_array($proof) || !array_is_list($proof) || !$proof || count($proof) > 8) {
        local_aiquizgen_output_response(400);
    }
    $checked = [];
    foreach ($proof as $dependency) {
        if (!is_array($dependency) || !is_int($dependency['id'] ?? null) || $dependency['id'] < 1
                || isset($checked[$dependency['id']]) || !is_string($dependency['revision'] ?? null)
                || !preg_match('/\A[a-f0-9]{40}\z/', $dependency['revision'])) {
            local_aiquizgen_output_response(400);
        }
        if (array_key_exists('clips', $dependency) || array_key_exists('mediaRun', $dependency)) {
            $clips = $dependency['clips'] ?? null;
            $run = $dependency['mediaRun'] ?? null;
            if (($dependency['profile'] ?? null) !== 'gemini-wav-v1' || isset($dependency['pages'])
                    || !is_string($run) || !preg_match('/\A[0-9a-f]{64}\z/', $run)
                    || !is_array($clips) || !array_is_list($clips) || !$clips || count($clips) > 30) {
                local_aiquizgen_output_response(400);
            }
            $previous = -1;
            foreach ($clips as $clip) {
                if (!is_int($clip) || $clip <= $previous || $clip % 60000 !== 0 || $clip >= 1800000) {
                    local_aiquizgen_output_response(400);
                }
                $previous = $clip;
            }
        } else if (array_key_exists('pages', $dependency) || array_key_exists('profile', $dependency)) {
            $pages = $dependency['pages'] ?? null;
            if (!in_array($dependency['profile'] ?? null, ['pdfium-v1', 'pdfium-v2', 'pdfium-v3', 'pdfium-v4', 'pdfium-v5', 'pdfium-v6', 'pdfium-v7', 'pdfium-v8', 'pdfium-v9', 'pdfium-v10', 'pdfium-v11'], true)
                    || !is_array($pages) || !array_is_list($pages)
                    || !$pages || count($pages) > moodle_plus_outputs::MAX_PDF_PAGES) {
                local_aiquizgen_output_response(400);
            }
            $previous = 0;
            foreach ($pages as $page) {
                if (!is_int($page) || $page <= $previous || $page > moodle_plus_outputs::MAX_PDF_PAGES) {
                    local_aiquizgen_output_response(400);
                }
                $previous = $page;
            }
        }
        $checked[$dependency['id']] = true;
    }
    return $proof;
}

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$courseid = optional_param('courseid', 0, PARAM_INT);
$access = moodle_plus_access::authorize($courseid, 'course');
if ($access !== 204) {
    local_aiquizgen_output_response($access);
}

$action = optional_param('action', '', PARAM_ALPHA);
$internal = in_array($action, ['prepare', 'pdf', 'pdfstream', 'media', 'verify', 'store'], true);
$method = $internal ? 'POST' : 'GET';
if ($_SERVER['REQUEST_METHOD'] !== $method) {
    header('Allow: ' . $method);
    local_aiquizgen_output_response(405);
}
$payload = [];
if ($internal) {
    $configured = $CFG->local_aiquizgen_gateway_secret ?? '';
    $sent = $_SERVER['HTTP_X_MOODLE_PLUS_SECRET'] ?? '';
    if (!is_string($configured) || strlen($configured) < 32 || !hash_equals($configured, $sent)) {
        local_aiquizgen_output_response(403);
    }
    $raw = file_get_contents('php://input', false, null, 0, 6 * moodle_plus_outputs::MAX_OUTPUT_BYTES + 16384);
    $payload = $raw === false ? null : json_decode($raw, true);
    if (!is_array($payload)) {
        local_aiquizgen_output_response(400);
    }
    if (!is_string($payload['sesskey'] ?? null) || !confirm_sesskey($payload['sesskey'])) {
        local_aiquizgen_output_response(403);
    }
}
$notebook = $internal ? ($payload['notebook'] ?? null) : optional_param('notebook', '', PARAM_RAW);
if (!is_string($notebook) || !preg_match('/\Anotebook:[a-zA-Z0-9_-]{1,112}\z/', $notebook)) {
    local_aiquizgen_output_response(400);
}

$outputs = new moodle_plus_outputs(get_course($courseid));
$id = optional_param('id', 0, PARAM_INT);
switch ($action) {
    case 'prepared':
        $prepared = $outputs->sources($notebook, [$id], true);
        local_aiquizgen_output_response($prepared['status'], $prepared['sources'][0] ?? []);
    case 'prepare':
        $sources = $payload['sources'] ?? null;
        if (!is_array($sources) || !array_is_list($sources) || !$sources || count($sources) > 8
                || array_filter($sources, static fn($id) => !is_int($id) || $id < 1)
                || count($sources) !== count(array_unique($sources))) {
            local_aiquizgen_output_response(400);
        }
        $prepared = $outputs->sources($notebook, $sources, true);
        local_aiquizgen_output_response($prepared['status'], ['sources' => $prepared['sources'] ?? []]);
    case 'pdf':
        $source = local_aiquizgen_output_proof([$payload['source'] ?? null])[0];
        $pdf = $outputs->pdf($notebook, $source['id'], $source['revision']);
        local_aiquizgen_output_response($pdf['status'], $pdf['status'] === 200 ? $pdf : []);
    case 'pdfstream':
        $source = local_aiquizgen_output_proof([$payload['source'] ?? null])[0];
        $pdf = $outputs->pdf($notebook, $source['id'], $source['revision'], true);
        if ($pdf['status'] !== 200) {
            local_aiquizgen_output_response($pdf['status']);
        }
        $file = $pdf['file'];
        $handle = $file->get_content_file_handle();
        if (!is_resource($handle)) {
            local_aiquizgen_output_response(404);
        }
        \core\session\manager::write_close();
        header('Content-Type: application/pdf');
        header('Content-Length: ' . $file->get_filesize());
        header('X-Moodle-Source-Filename: ' . rawurlencode($file->get_filename()));
        fpassthru($handle);
        fclose($handle);
        exit;
    case 'media':
        $source = local_aiquizgen_output_proof([$payload['source'] ?? null])[0];
        $resolved = $outputs->media($notebook, $source['id'], $source['revision']);
        if ($resolved['status'] !== 200) {
            local_aiquizgen_output_response($resolved['status']);
        }
        $file = $resolved['file'];
        if (($payload['inspect'] ?? false) === true) {
            local_aiquizgen_output_response(200, ['filename' => $file->get_filename()]);
        }
        $handle = $file->get_content_file_handle();
        if (!is_resource($handle)) {
            local_aiquizgen_output_response(404);
        }
        \core\session\manager::write_close();
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . $file->get_filesize());
        fpassthru($handle);
        fclose($handle);
        exit;
    case 'verify':
        $proof = local_aiquizgen_output_proof($payload['proof'] ?? null);
        local_aiquizgen_output_response($outputs->sources_are_current($notebook, $proof) ? 200 : 404);
    case 'store':
        $definition = $payload['definition'] ?? null;
        $proof = local_aiquizgen_output_proof($payload['proof'] ?? null);
        $text = $payload['text'] ?? null;
        if (!is_array($definition) || !is_string($text) || $text === '' || strlen($text) > moodle_plus_outputs::MAX_OUTPUT_BYTES) {
            local_aiquizgen_output_response(400);
        }
        foreach (['id' => 128, 'revision' => 128, 'model' => 128, 'title' => 8192] as $property => $limit) {
            if (!is_string($definition[$property] ?? null) || strlen($definition[$property]) > $limit) {
                local_aiquizgen_output_response(400);
            }
        }
        $output = $outputs->store($notebook, $proof, $definition, $text);
        local_aiquizgen_output_response($output ? 201 : 404, $output ? ['output' => $output] : []);
    case 'list':
        local_aiquizgen_output_response(200, ['outputs' => $outputs->list($notebook), 'sesskey' => sesskey()]);
    case 'read':
    case 'download':
        $output = $outputs->read($notebook, $id);
        if (!$output) {
            local_aiquizgen_output_response(404);
        }
        if ($action === 'read') {
            $module = (new moodle_plus_exports(get_course($courseid)))->module($output);
            local_aiquizgen_output_response(200, ['output' => $output, 'canSave' => moodle_plus_exports::can_stage($courseid, $module)]);
        }
        \core\session\manager::write_close();
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="moodle-output-' . $id . '.txt"');
        echo $output['text'];
        exit;
    default:
        local_aiquizgen_output_response(404);
}
