<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace mod_mpassistant;

use local_aiquizgen\moodle_plus_files;
use local_aiquizgen\moodle_plus_outputs;
use moodle_exception;

/** Server-owned source selection and revision checks for native Moodle activities. */
final class assistant {
    public static function call(int $course, string $action, array $data): array {
        global $CFG;
        $gateway = get_config('mod_mpassistant', 'gateway');
        $key = $CFG->local_aiquizgen_gateway_secret ?? '';
        if (!$gateway || !$key || !in_array($action, ['ask', 'catalog', 'pdf-status'], true)) {
            throw new moodle_exception('activityunavailable', 'mod_mpassistant');
        }
        $curl = curl_init(rtrim($gateway, '/') . '/moodle-plus/internal/assistant/' . $course . '/' . $action);
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => $action === 'ask' ? 130 : 15,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Moodle-Plus-Secret: ' . $key],
            CURLOPT_POSTFIELDS => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        $result = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($action === 'catalog' && $status === 404) {
            return ['sources' => [], 'missing' => true];
        }
        if ($action === 'ask' && is_string($result) && in_array($status, [409, 422, 502, 504], true)) {
            $detail = json_decode($result, true, 16)['detail'] ?? null;
            return ['failed' => true, 'usage' => is_array($detail) ? ($detail['usage'] ?? null) : null,
                'missing_pdf' => $status === 409 && is_array($detail) && is_string($detail['missing_pdf'] ?? null)
                    ? $detail['missing_pdf'] : null];
        }
        if (!is_string($result) || $status !== 200) {
            throw new moodle_exception('activityunavailable', 'mod_mpassistant');
        }
        return json_decode($result, true, 16, JSON_THROW_ON_ERROR);
    }

    /** Only the teacher can inspect available sources. Never fetch notes or conversations. */
    public static function catalog(int $course, string $book): array {
        if (!preg_match('/^notebook:[a-zA-Z0-9_-]+$/D', $book)) {
            return [];
        }
        $catalog = self::call($course, 'catalog', ['notebook' => $book]);
        if (!empty($catalog['missing'])) {
            return [];
        }
        $sources = [];
        foreach ($catalog['sources'] as $source) {
            $sources[$source['key']] = $source + ['kind' => 'source'];
        }
        foreach ((new moodle_plus_files(get_course($course)))->references($book) as $file) {
            $pdf = $file['mimetype'] === 'application/pdf';
            if (($pdf && $file['bytes'] <= moodle_plus_outputs::MAX_STREAMED_PDF_BYTES) || ($file['mimetype'] === 'text/plain' && $file['bytes'] <= 262144)) {
                $key = 'file:' . $file['id'];
                $sources[$key] = ['key' => $key, 'title' => $file['filename'], 'revision' => $file['revision'],
                    'kind' => $pdf ? 'pdf' : 'text', 'id' => $file['id']];
            }
        }
        return $sources;
    }

    /** Parse a teacher-checked transcript without treating its text as HTML or instructions. */
    public static function reviewed_passages(string $input): array {
        $items = [];
        foreach (preg_split('/\R/u', trim($input), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
            if (count($items) >= 20 || !preg_match('/^\s*([0-9۰-۹٠-٩]{1,3})\s*\|\s*(\S.*)$/uD', $line, $match)) {
                throw new \invalid_parameter_exception('Invalid reviewed PDF passage');
            }
            $digits = array_combine(preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY),
                str_split('01234567890123456789'));
            $page = (int)strtr($match[1], $digits);
            $text = trim($match[2]);
            if ($page < 1 || $page > moodle_plus_outputs::MAX_PDF_PAGES ||
                    trim($text) === '' || \core_text::strlen($text) > 500 || str_contains($text, '�')) {
                throw new \invalid_parameter_exception('Invalid reviewed PDF passage');
            }
            $items[] = ['page' => $page, 'text' => $text];
        }
        usort($items, static fn($a, $b) => $a['page'] <=> $b['page']);
        return $items;
    }

    public static function blocked(array $access): bool {
        global $USER, $DB;
        if (!$access['instance']->restrictactivequiz) {
            return false;
        }
        return $DB->record_exists_sql("SELECT 1 FROM {quiz_attempts} a JOIN {quiz} q ON q.id=a.quiz
            WHERE q.course=? AND a.userid=? AND a.preview=0 AND a.state IN ('inprogress','overdue')",
            [$access['course']->id, $access['preview']->learnerid ?? $USER->id]);
    }

    /** A teacher preview can use only material available to both the teacher and the chosen learner. */
    public static function scope(array $access): array {
        $scope = self::resolve($access['instance']);
        if ($preview = $access['preview'] ?? null) {
            $files = new moodle_plus_files($access['course']);
            $scope = array_filter($scope, static fn(array $source) =>
                !isset($source['cmid']) || $files->can_read_module($source['cmid'], $preview->learnerid));
        }
        return $scope;
    }

    /** A student only sees the intersection of the published snapshot and current available revisions. */
    public static function resolve(\stdClass $instance): array {
        if (!\local_aiquizgen\moodle_plus_access::is_enabled_for($instance->course)) {
            return [];
        }
        $settings = json_decode($instance->settingsjson, true, flags: JSON_THROW_ON_ERROR);
        $book = $settings['notebook'];
        $files = new moodle_plus_files(get_course($instance->course));
        $catalog = self::call($instance->course, 'catalog', ['notebook' => $book]);
        $direct = array_column($catalog['sources'], null, 'key');
        $denied = false;
        $scope = [];
        foreach (empty($catalog['missing']) ? $settings['sources'] : [] as $source) {
            $key = $source['key'];
            if ($source['kind'] === 'source') {
                if (($direct[$key]['revision'] ?? null) !== $source['revision']) {
                    continue;
                }
            } else {
                $ref = $files->reference($source['id'], $book);
                if (!$ref || $ref['metadata']['revision'] !== $source['revision']) {
                    // A learner-specific restriction must never suspend an activity for everyone.
                    $denied = $denied || self::revision_exists($instance->course, $book, $source);
                    continue;
                }
                $source['file'] = $ref['file'];
                $meta = $ref['metadata'];
                $source['cmid'] = $meta['cmid'];
                if ($source['reading']) {
                    $source['url'] = $meta['kind'] === 'resource'
                        ? new \moodle_url('/mod/resource/view.php', ['id' => $meta['cmid']])
                        : \moodle_url::make_pluginfile_url(\context_module::instance($meta['cmid'])->id,
                            'mod_folder', 'content', 0, $meta['path'], $meta['filename'], true);
                }
            }
            $scope[$key] = $source;
        }
        $latch = 'suspended_' . $instance->id;
        if (!$scope && !$denied && !get_config('mod_mpassistant', $latch)) {
            set_config($latch, hash('sha256', $instance->settingsjson), 'mod_mpassistant');
        }
        if (get_config('mod_mpassistant', $latch) === hash('sha256', $instance->settingsjson)) {
            return [];
        }
        return $scope;
    }

    /** Check existence only. This must not return metadata to a viewer denied access by Moodle. */
    private static function revision_exists(int $course, string $book, array $source): bool {
        global $DB;
        $record = $DB->get_record('local_aiquizgen_mpsource', ['id' => $source['id'], 'courseid' => $course,
            'notebookid' => $book, 'contenthash' => $source['revision']]);
        if (!$record || !$DB->record_exists('course_modules', ['course' => $course, 'id' => $record->cmid,
                'deletioninprogress' => 0])) {
            return false;
        }
        $file = get_file_storage()->get_file_by_id($record->storedfileid);
        return $file && $file->get_contenthash() === $source['revision'];
    }

    /** Transfer only the revision already resolved for the current learner. */
    private static function prepare_pdf(int $course, string $notebook, array $source, int $timeout): bool {
        global $CFG;
        $gateway = get_config('mod_mpassistant', 'gateway');
        $secret = $CFG->local_aiquizgen_gateway_secret ?? '';
        $file = $source['file'];
        if (!$gateway || !$secret || !preg_match('/^file:[1-9]\d{0,18}$/D', $source['key'])
                || !preg_match('/^notebook:[a-zA-Z0-9_-]{1,112}$/D', $notebook)
                || $file->get_contenthash() !== $source['revision']
                || $file->get_mimetype() !== 'application/pdf'
                || $file->get_filesize() > moodle_plus_outputs::MAX_STREAMED_PDF_BYTES) {
            throw new moodle_exception('activityunavailable', 'mod_mpassistant');
        }
        $input = $file->get_content_file_handle();
        if (!is_resource($input)) {
            throw new moodle_exception('activityunavailable', 'mod_mpassistant');
        }
        try {
            $curl = curl_init(rtrim($gateway, '/') . '/moodle-plus/internal/assistant/' . $course . '/pdf-prepare');
            curl_setopt_array($curl, [CURLOPT_UPLOAD => true, CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_RETURNTRANSFER => true,
                CURLOPT_INFILE => $input, CURLOPT_INFILESIZE => $file->get_filesize(),
                CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => $timeout,
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/pdf', 'Expect:', 'X-Moodle-Plus-Secret: ' . $secret,
                    'X-Moodle-Source-Digest: ' . $source['revision'],
                    'X-Moodle-PDF-Notebook: ' . $notebook, 'X-Moodle-PDF-Source: ' . $source['key'],
                ]]);
            $result = curl_exec($curl);
            $code = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($code === 503) {
                return false;
            }
            if (!is_string($result) || $code !== 200 || empty(json_decode($result, true, 16)['prepared'])) {
                throw new moodle_exception('activityunavailable', 'mod_mpassistant');
            }
            return true;
        } finally {
            fclose($input);
        }
    }

    public static function ask(array $access, array $scope, string $question, array $history): array {
        $instance = $access['instance'];
        $config = json_decode($instance->settingsjson, true, flags: JSON_THROW_ON_ERROR);
        $documents = [];
        $pdfs = [];
        foreach ($scope as $source) {
            $document = array_intersect_key($source, array_flip(['key', 'kind', 'revision', 'reviewed']));
            if ($document['kind'] === 'pdf' && isset($source['file'])) {
                $document['kind'] = 'prepared_pdf';
                $pdfs[$source['key']] = $source;
            } else if (isset($source['file'])) {
                $document['data'] = base64_encode($source['file']->get_content());
            }
            $documents[] = $document;
        }
        $usageid = usage::begin($access);
        $outcome = 'failed';
        $reported = null;
        try {
            if ($pdfs) {
                $status = self::call($instance->course, 'pdf-status', [
                    'notebook' => $config['notebook'], 'documents' => array_values(array_map(
                        static fn($pdf) => array_intersect_key($pdf, array_flip(['key', 'revision'])), $pdfs)),
                ]);
                $missing = array_diff_key($pdfs, array_fill_keys($status['ready'] ?? [], true));
                $deadline = microtime(true) + 60;
                foreach ($missing as $source) {
                    $delay = 250000;
                    while (true) {
                        $remaining = min(45, (int)($deadline - microtime(true)));
                        if ($remaining < 1 || !self::still_accessible($access, $scope)) {
                            throw new moodle_exception('activityunavailable', 'mod_mpassistant');
                        }
                        if (self::prepare_pdf($instance->course, $config['notebook'], $source, $remaining)) {
                            break;
                        }
                        usleep($delay);
                        $delay = min(2000000, $delay * 2);
                    }
                }
                if ($missing && !self::still_accessible($access, $scope)) {
                    $outcome = 'withheld';
                    throw new moodle_exception('activityunavailable', 'mod_mpassistant');
                }
            }
            $payload = ['notebook' => $config['notebook'], 'documents' => $documents,
            'question' => $question, 'instructions' => $config['instructions'],
            'answer_policy' => $config['answerpolicy'] ?? 'source_only',
            'language' => $config['language'] ?? 'fa', 'history' => array_values(array_map(
                static fn($turn) => ['question' => $turn['question'], 'answer' => $turn['answer'],
                    'citations' => array_values(array_map(
                        static fn($ref) => array_intersect_key($ref, array_flip(['key', 'revision', 'page', 'paragraph', 'quote'])),
                        $turn['citations'] ?? []))],
                array_slice($history, -6)))];
            $result = self::call($instance->course, 'ask', $payload);
            // A prepared manifest may expire or be evicted between checking status and asking.
            $missingkey = $result['missing_pdf'] ?? '';
            if (isset($pdfs[$missingkey]) && empty($result['usage']) && self::still_accessible($access, $scope)
                    && self::prepare_pdf($instance->course, $config['notebook'], $pdfs[$missingkey], 45)
                    && self::still_accessible($access, $scope)) {
                $result = self::call($instance->course, 'ask', $payload);
            }
            $reported = is_array($result['usage'] ?? null) ? $result['usage'] : null;
            if (!empty($result['failed'])) {
                throw new moodle_exception('activityunavailable', 'mod_mpassistant');
            }
            if (!self::still_accessible($access, $scope)) {
                $outcome = 'withheld';
                throw new moodle_exception('activityunavailable', 'mod_mpassistant');
            }
            foreach ($result['citations'] as &$citation) {
                if (!isset($scope[$citation['key']])) {
                    $outcome = 'withheld';
                    throw new moodle_exception('activityunavailable', 'mod_mpassistant');
                }
                $citation['revision'] = $scope[$citation['key']]['revision'];
            }
            $outcome = $result['answer'] === '' ? 'abstain' : 'grounded';
            unset($result['usage']);
            return $result + ['usageid' => $usageid];
        } finally {
            usage::finish($usageid, $outcome, $reported);
        }
    }

    /** Withhold generated material if the effective activity or source scope changed during the request. */
    public static function still_accessible(array $access, array $scope): bool {
        $preview = $access['preview'] ?? null;
        $fresh = activity::refresh_view($access['cm']->id, $preview);
        return $fresh && (!$preview || $preview->can_access($fresh)) && !self::blocked($fresh)
            && $fresh['instance']->settingsjson === $access['instance']->settingsjson
            && array_keys(self::scope($fresh)) === array_keys($scope);
    }
}
