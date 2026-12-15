<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use core\http_client;
use moodle_exception;

/** Transport for the installation-scoped durable processing API. */
final class processing_client {
    /** @var int Maximum response size supported by Moodle status requests. */
    private const MAX_BODY_BYTES = 2097152;

    /** @return string Stable identity of the configured processing installation. */
    public static function installation_id(): string {
        return self::request('GET', '/v1/identity')['installationId'];
    }

    /**
     * Writes or searches the course-scoped knowledge index through the bound installation.
     *
     * @param string $operation index, search or revoke
     * @param array $payload authorized request data
     * @return array response to be validated by the respective knowledge operation
     */
    public static function knowledge(string $operation, array $payload, ?string $origin = null): array {
        if (!in_array($operation, ['index', 'search', 'revoke'], true)) {
            throw new \coding_exception('Invalid knowledge operation.');
        }
        return self::request('POST', '/v1/knowledge/' . $operation, $payload, origin: $origin ?? self::installation_id());
    }

    /**
     * Send verified evidence to the answer operation using the bound installation.
     *
     * @param array $payload approved request data
     * @param string|null $origin bound processing installation
     * @return array provisional processing result
     */
    public static function assistant_answer(array $payload, ?string $origin = null): array {
        return self::request('POST', '/v1/assistant/answer', $payload, origin: $origin ?? self::installation_id());
    }

    /** Start a short-lived request using the private learner-session owner token. */
    public static function assistant_submit(array $payload, string $origin, string $owner): array {
        return self::request('POST', '/v1/assistant/answer-requests', $payload, origin: $origin, assistantowner: $owner);
    }

    /** Collect the result for one previously accepted learner request. */
    public static function assistant_poll(string $id, string $origin, string $owner): array {
        if (!self::is_installation_id($id)) {
            throw new moodle_exception('processinginvalid', 'local_rayeshcore');
        }
        return self::request('POST', '/v1/assistant/answer-requests/' . $id . '/poll', origin: $origin, assistantowner: $owner);
    }

    /**
     * Fetch redacted installation operations, optionally scoped to a native course.
     *
     * @param int $courseid optional course filter
     * @return array validated aggregate health and failure identifiers
     */
    public static function operations(int $courseid = 0): array {
        require_capability('moodle/site:viewreports', \context_system::instance());
        return self::request('GET', '/v1/operations' . ($courseid > 0 ? '?courseId=' . $courseid : ''));
    }

    /**
     * Submit a validated, authorized snapshot.
     *
     * @param int $courseid Moodle course ID
     * @param string $workload backend worker pool
     * @param array $intent immutable processing input
     * @param string $key operation idempotency key
     * @return array job receipt
     */
    public static function submit(int $courseid, string $workload, array $intent, string $key, ?string $origin = null): array {
        return self::request('POST', '/v1/jobs', [
            'courseId' => (string) $courseid,
            'workload' => $workload,
            'intent' => $intent,
        ], $key, $origin);
    }

    /**
     * Send only the exact authorized bytes on the bounded, installation-fenced media route.
     *
     * @param int $courseid current Moodle course
     * @param int $sourceid exact Source Revision
     * @param array $recording validated Moodle file and duration
     * @param array $configuration approved language and range
     * @param string $fingerprint SHA-256 of exact source bytes
     * @param string $key submission idempotency key
     * @param string $origin bound processing installation
     * @return array processing receipt
     */
    public static function submit_media(
        int $courseid,
        int $sourceid,
        array $recording,
        array $configuration,
        string $fingerprint,
        string $key,
        string $origin,
    ): array {
        $file = $recording['file']->get_content_file_handle();
        if (!is_resource($file)) {
            throw new moodle_exception('sourceunavailable', 'local_rayeshcore');
        }
        try {
            return self::request('POST', '/v1/jobs/media', null, $key, $origin, [
                'body' => $file,
                'headers' => [
                    'Content-Type' => 'audio/wav', 'Content-Length' => (string) $recording['size'],
                    'X-Rayesh-Course-Id' => (string) $courseid, 'X-Rayesh-Source-Revision' => (string) $sourceid,
                    'X-Rayesh-Source-Sha256' => $fingerprint, 'X-Rayesh-Language' => $configuration['language'],
                    'X-Rayesh-Range-Start-Ms' => (string) $configuration['range']['startMs'],
                    'X-Rayesh-Range-End-Ms' => (string) $configuration['range']['endMs'],
                ],
            ]);
        } finally {
            if (is_resource($file)) {
                fclose($file);
            }
        }
    }

    /**
     * Fetch an installation-scoped job receipt.
     *
     * @param string $jobid backend job UUID
     * @return array job receipt
     */
    public static function status(string $jobid, ?string $origin = null): array {
        return self::request('GET', self::job_path($jobid), origin: $origin);
    }

    /**
     * Cancel an installation-scoped job.
     *
     * @param string $jobid backend job UUID
     * @return array job receipt
     */
    public static function cancel(string $jobid, ?string $origin = null): array {
        return self::request('POST', self::job_path($jobid) . '/cancellation', origin: $origin);
    }

    /**
     * Cancels a job whose submit receipt may not have reached Moodle.
     *
     * @param string $key operation idempotency key
     * @return array job receipt or cancellation confirmation
     */
    public static function cancel_submission(string $key, ?string $origin = null): array {
        return self::request('POST', '/v1/jobs/cancellation', null, $key, $origin);
    }

    /**
     * Erases a processing submission even if Moodle did not receive its job ID.
     *
     * @param string $key original submission key
     */
    public static function erase_submission(string $key, string $origin): void {
        self::request('POST', '/v1/jobs/erasure', null, $key, $origin);
    }

    /**
     * Constructs a path using a validated backend identifier.
     *
     * @param string $jobid backend job UUID
     * @return string
     */
    private static function job_path(string $jobid): string {
        if (!preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $jobid)) {
            throw new moodle_exception('processinginvalid', 'local_rayeshcore');
        }
        return '/v1/jobs/' . $jobid;
    }

    /**
     * Calls the configured service with bounded request and response handling.
     *
     * @param string $method HTTP method
     * @param string $path fixed API path
     * @param array|null $payload body fields
     * @param string|null $key operation idempotency key
     * @return array
     */
    private static function request(
        string $method,
        string $path,
        ?array $payload = null,
        ?string $key = null,
        ?string $origin = null,
        ?array $upload = null,
        ?string $assistantowner = null,
    ): array {
        $endpoint = trim((string) get_config('local_rayeshcore', 'processing_endpoint'));
        $token = trim((string) get_config('local_rayeshcore', 'processing_secret'));
        $parts = parse_url($endpoint);
        if (
            $token === '' || preg_match('/[\x00-\x20\x7f]/', $token)
            || filter_var($endpoint, FILTER_VALIDATE_URL) === false
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
        ) {
            throw new moodle_exception('processingunavailable', 'local_rayeshcore');
        }

        $headers = ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'];
        if ($origin !== null) {
            if (!self::is_installation_id($origin)) {
                throw new moodle_exception('processingunavailable', 'local_rayeshcore');
            }
            $headers['X-Rayesh-Installation-Id'] = $origin;
        }
        if ($assistantowner !== null) {
            if (!preg_match('/\A[0-9a-f]{32}\z/', $assistantowner)) {
                throw new moodle_exception('processinginvalid', 'local_rayeshcore');
            }
            $headers['X-Rayesh-Assistant-Owner'] = $assistantowner;
        }
        $assistant = str_starts_with($path, '/v1/assistant/');
        $successcodes = $assistant ? [200, 202] : [200, 201];
        $options = [
            'verify' => true,
            'allow_redirects' => false,
            'http_errors' => false,
            'connect_timeout' => 3,
            'timeout' => 10,
            'read_timeout' => 3,
            'stream' => true,
        ];
        if ($key !== null) {
            if (!preg_match('/\A[\x21-\x7e]{1,128}\z/', $key)) {
                throw new moodle_exception('processinginvalid', 'local_rayeshcore');
            }
            $headers['Idempotency-Key'] = $key;
        }
        if ($payload !== null) {
            $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
            if ($body === false || strlen($body) > self::MAX_BODY_BYTES) {
                throw new moodle_exception('processinginvalid', 'local_rayeshcore');
            }
            $options['body'] = $body;
            $headers['Content-Type'] = 'application/json';
        }
        if ($upload !== null) {
            $options['body'] = $upload['body'];
            $headers += $upload['headers'];
        }
        $options['headers'] = $headers;

        try {
            $response = (new http_client())->request($method, rtrim($endpoint, '/') . $path, $options);
            $status = $response->getStatusCode();
            $stream = $response->getBody();
            try {
                $body = '';
                $deadline = hrtime(true) + 10_000_000_000;
                while ((in_array($status, $successcodes, true) || ($origin !== null && $status === 409)) && !$stream->eof()) {
                    if (hrtime(true) > $deadline) {
                        throw new \RuntimeException();
                    }
                    $chunk = $stream->read(min(8192, self::MAX_BODY_BYTES + 1 - strlen($body)));
                    if ($chunk === '' && $stream->eof()) {
                        break;
                    }
                    $body .= $chunk;
                    if ($chunk === '' || strlen($body) > self::MAX_BODY_BYTES) {
                        throw new \RuntimeException();
                    }
                }
            } finally {
                $stream->close();
            }
        } catch (\Exception) {
            throw new moodle_exception('processingunavailable', 'local_rayeshcore');
        }

        if (in_array($status, [400, 413, 415, 422], true)) {
            throw new moodle_exception('processinginvalid', 'local_rayeshcore');
        }
        if ($status === 404) {
            throw new moodle_exception('processingnotfound', 'local_rayeshcore');
        }
        if ($status === 409) {
            if ($origin !== null && (json_decode($body, true)['error'] ?? null) === 'installation_identity_mismatch') {
                throw new moodle_exception('processingunavailable', 'local_rayeshcore');
            }
            throw new moodle_exception('processingconflict', 'local_rayeshcore');
        }
        if ($status === 429) {
            throw new moodle_exception('processingquota', 'local_rayeshcore');
        }
        $job = json_decode($body, true);
        if (str_starts_with($path, '/v1/knowledge/') && in_array($status, [200, 201], true) && is_array($job)) {
            return $job;
        }
        if ($assistant && in_array($status, $successcodes, true) && is_array($job)) {
            return $job;
        }
        if ($path === '/v1/identity' && $status === 200 && is_array($job)
                && self::is_installation_id($job['installationId'] ?? null)) {
            return ['installationId' => $job['installationId']];
        }
        if (str_starts_with($path, '/v1/operations') && $status === 200 && is_array($job)) {
            return operator_reports::validate_processing($job);
        }
        if ($path === '/v1/jobs/cancellation' && $status === 200 && $job === ['status' => 'cancelled']) {
            return $job;
        }
        if ($path === '/v1/jobs/erasure') {
            if ($status === 200 && $job === ['status' => 'erased']) {
                return $job;
            }
            throw new moodle_exception('processingunavailable', 'local_rayeshcore');
        }
        if (
            !in_array($status, [200, 201], true) || !is_array($job)
            || !is_string($job['id'] ?? null) || !is_string($job['courseId'] ?? null)
            || !preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $job['id'])
            || !preg_match('/\A[1-9][0-9]*\z/', $job['courseId'])
            || !in_array($job['workload'] ?? null, ['quiz', 'media', 'assistance'], true)
            || !in_array($job['status'] ?? null, ['queued', 'running', 'succeeded', 'failed', 'cancelled'], true)
            || !is_int($job['attempt'] ?? null) || $job['attempt'] < 0 || !array_key_exists('result', $job)
        ) {
            throw new moodle_exception('processingunavailable', 'local_rayeshcore');
        }
        return $job;
    }

    /** @return bool Whether a candidate is a canonical backend installation UUID. */
    private static function is_installation_id(mixed $id): bool {
        return is_string($id) && preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $id);
    }
}
