<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace mod_rayeshassistant;

use Closure;
use local_rayeshcore\course_knowledge;
use local_rayeshcore\processing_client;
use moodle_exception;

/** Prepares and releases a single-turn Generated Explain candidate for the synthetic pilot. */
final class generated_explain {
    // Leave room for Moodle's current three-second HTTP read timeout until live qualification.
    private const DEADLINE_MS = 2500;
    private const ASYNC_DEADLINE_MS = 45000;
    private const COLLECTION_SECONDS = 30;

    private readonly Closure $send;

    /** @param Closure|null $send Processing transport, defaulting to the bound Moodle client. */
    public function __construct(?Closure $send = null) {
        $this->send = $send ?? processing_client::assistant_answer(...);
    }

    /** Return the one explicitly enabled synthetic pilot publication for this native activity. */
    public static function pilot_publication(int $cmid): ?int {
        $pilot = get_config('mod_rayeshassistant', 'generated_explain_pilot');
        if (!is_string($pilot) || !preg_match('/\A([1-9][0-9]{0,17}):([1-9][0-9]{0,17})\z/', $pilot, $ids)
                || (int) $ids[1] !== $cmid) {
            return null;
        }
        return (int) $ids[2];
    }

    /** Buffer the candidate and keep its generation manifest internal to this request. */
    public function prepare(int $cmid, int $courseid, int $publicationid, string $question, bool $defer = false): array {
        global $USER;

        $userid = (int) $USER->id;
        $failure = answer::outcome('unavailable', 'explain');
        $manifest = course_knowledge::assistant_evidence($courseid, $publicationid);
        if ($manifest['status'] !== 'ready') {
            return $manifest['status'] === 'oversized' ? $failure + ['reason' => 'transcript_too_large'] : $failure;
        }

        $evidence = [];
        foreach ($manifest['anchors'] as $index => $anchor) {
            $evidence[] = ['id' => 'E' . ($index + 1), 'text' => $anchor['text']];
        }
        $access = activity::refresh_view($cmid);
        if (!$access || (int) $access['course']->id !== $courseid || $access['instance']->mode !== 'explain'
                || self::pilot_publication($cmid) !== $publicationid
                || !in_array($publicationid, activity::publication_ids((int) $access['instance']->id), true)) {
            return $failure;
        }
        if (assessment_policy::blocks($courseid)) {
            return answer::outcome('protected', 'explain');
        }
        $payload = [
            'requestId' => bin2hex(random_bytes(16)), 'question' => $question, 'language' => 'fa', 'policy' => 'explain',
            'evidence' => $evidence, 'deadlineMs' => (int) (microtime(true) * 1000)
                + ($defer ? self::ASYNC_DEADLINE_MS : self::DEADLINE_MS),
        ];
        try {
            if ($defer) {
                return self::enqueue($cmid, $userid, $manifest, $payload);
            }
            $result = ($this->send)($payload, $manifest['origin']);
        } catch (moodle_exception) {
            return $failure;
        }
        return self::buffer($cmid, $userid, $manifest, $result);
    }

    /** Admit one request per Moodle session without retaining its question or transcript in the session. */
    private static function enqueue(int $cmid, int $userid, array $manifest, array $payload): array {
        global $SESSION;

        if (self::has_pending($cmid)) {
            return answer::outcome('pending', 'explain');
        }
        $SESSION->rayesh_explain_owner ??= bin2hex(random_bytes(16));
        $result = processing_client::assistant_submit($payload, $manifest['origin'], $SESSION->rayesh_explain_owner);
        $id = $result['id'] ?? null;
        if (($result['status'] ?? null) !== 'pending' || !is_string($id)
                || !preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/', $id)) {
            return answer::outcome('unavailable', 'explain');
        }
        $SESSION->rayesh_explain_pending = [
            'id' => $id, 'cmid' => $cmid, 'userid' => $userid, 'publicationid' => $manifest['publicationid'],
            'origin' => $manifest['origin'], 'digest' => self::manifest_digest($manifest),
            'expires' => intdiv($payload['deadlineMs'], 1000) + self::COLLECTION_SECONDS,
        ];
        return answer::outcome('pending', 'explain');
    }

    /** Return whether the current learner has a collectable result for this activity. */
    public static function has_pending(int $cmid): bool {
        return self::pending($cmid) !== null;
    }

    /** Drop the Moodle handle. The processor independently expires uncollected results. */
    public static function discard_pending(int $cmid): void {
        global $SESSION;

        if (($SESSION->rayesh_explain_pending['cmid'] ?? null) === $cmid) {
            unset($SESSION->rayesh_explain_pending);
        }
    }

    /** Collect an asynchronous response and confirm that it still matches the input manifest. */
    public static function collect(int $cmid, int $courseid, int $publicationid): array {
        global $SESSION;

        $failure = answer::outcome('unavailable', 'explain');
        $pending = self::pending($cmid);
        if (!$pending || $pending['publicationid'] !== $publicationid) {
            self::discard_pending($cmid);
            return $failure;
        }
        try {
            $result = processing_client::assistant_poll($pending['id'], $pending['origin'], $SESSION->rayesh_explain_owner);
        } catch (moodle_exception $exception) {
            if ($exception->errorcode === 'processingunavailable') {
                return answer::outcome('pending', 'explain');
            }
            self::discard_pending($cmid);
            return $failure;
        }
        if (($result['status'] ?? null) === 'pending' && ($result['id'] ?? null) === $pending['id']) {
            return answer::outcome('pending', 'explain');
        }
        self::discard_pending($cmid);
        if (($result['status'] ?? null) !== 'candidate') {
            return $failure;
        }
        $manifest = course_knowledge::assistant_evidence($courseid, $publicationid);
        if ($manifest['status'] !== 'ready' || !hash_equals($pending['digest'], self::manifest_digest($manifest))) {
            return $failure;
        }
        return self::buffer($cmid, $pending['userid'], $manifest, $result);
    }

    /** Find only a current, actor-bound handle. */
    private static function pending(int $cmid): ?array {
        global $SESSION, $USER;

        $pending = $SESSION->rayesh_explain_pending ?? null;
        if (!$pending || $pending['cmid'] !== $cmid) {
            return null;
        }
        if ($pending['userid'] !== (int) $USER->id || $pending['expires'] <= time() || empty($SESSION->rayesh_explain_owner)) {
            self::discard_pending($cmid);
            return null;
        }
        return $pending;
    }

    /** Bind the ordered, exact approved anchors without copying their content into the session. */
    private static function manifest_digest(array $manifest): string {
        return hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR));
    }

    /** Attach a validated candidate to its exact Moodle manifest for final release. */
    private static function buffer(int $cmid, int $userid, array $manifest, array $result): array {
        $failure = answer::outcome('unavailable', 'explain');
        if (($result['status'] ?? null) !== 'candidate') {
            return $failure;
        }
        $ids = array_map(static fn(int $index): string => 'E' . ($index + 1), array_keys($manifest['anchors']));
        $candidate = self::candidate($result['candidate'] ?? null, $ids);
        if ($candidate === null) {
            return $failure;
        }
        return answer::outcome('buffered', 'explain') + ['generation' => [
            'cmid' => $cmid, 'userid' => $userid, 'manifest' => $manifest, 'candidate' => $candidate,
        ]];
    }

    /** Release the verified plain-text candidate only if its complete input is still authorized. */
    public static function release(int $cmid, int $courseid, array $buffer, array $scope): array {
        global $USER;

        $manifest = $buffer['manifest'];
        if ($buffer['cmid'] !== $cmid || $buffer['userid'] !== (int) $USER->id
                || self::pilot_publication($cmid) !== $manifest['publicationid']
                || !course_knowledge::reauthorize_assistant_evidence($courseid, $manifest, $scope)) {
            return answer::outcome('unavailable', 'explain');
        }

        $candidate = $buffer['candidate'];
        $anchors = $manifest['anchors'];
        $transcript = get_fast_modinfo($courseid)->get_cms()[$anchors[0]['cmid']] ?? null;
        if (!$transcript) {
            return answer::outcome('unavailable', 'explain');
        }
        $citations = [];
        foreach (array_merge([$candidate['directAnswer'], $candidate['example'], $candidate['clarifyingQuestion']],
                $candidate['explanation'], $candidate['limitations']) as $block) {
            foreach ($block['evidenceIds'] ?? [] as $id) {
                $citations[$id] = $anchors[(int) substr($id, 1) - 1] + ['title' => $transcript->name];
            }
        }
        $status = $candidate['decision'] === 'answer' ? 'grounded' : $candidate['decision'];
        return ['status' => $status, 'mode' => 'explain', 'citations' => $citations, 'generated' => $candidate, 'assistantcmid' => $cmid];
    }

    /** Validate the service boundary and leave citation identity resolution to Moodle. */
    private static function candidate(mixed $value, array $ids): ?array {
        $keys = ['schemaVersion', 'language', 'decision', 'directAnswer', 'explanation', 'example', 'clarifyingQuestion', 'limitations'];
        if (!is_array($value) || count($value) !== count($keys) || array_diff($keys, array_keys($value))
                || $value['schemaVersion'] !== 1 || $value['language'] !== 'fa'
                || !in_array($value['decision'], ['answer', 'clarify', 'abstain'], true)) {
            return null;
        }
        foreach (['directAnswer', 'example', 'clarifyingQuestion'] as $key) {
            if ($value[$key] !== null && !self::valid_block($value[$key], $ids)) {
                return null;
            }
        }
        foreach (['explanation', 'limitations'] as $key) {
            if (!is_array($value[$key]) || !array_is_list($value[$key]) || count($value[$key]) > 8) {
                return null;
            }
            foreach ($value[$key] as $block) {
                if (!self::valid_block($block, $ids)) {
                    return null;
                }
            }
        }
        if ($value['decision'] === 'answer') {
            if (empty($value['directAnswer']['evidenceIds']) || !$value['explanation'] || $value['clarifyingQuestion'] !== null) {
                return null;
            }
            foreach (array_merge($value['explanation'], $value['example'] === null ? [] : [$value['example']]) as $block) {
                if (!$block['evidenceIds']) {
                    return null;
                }
            }
        } else if ($value['directAnswer'] !== null || $value['explanation'] || $value['example'] !== null
                || ($value['decision'] === 'clarify' && $value['clarifyingQuestion'] === null)
                || ($value['decision'] === 'abstain' && ($value['clarifyingQuestion'] !== null || !$value['limitations']))) {
            return null;
        }
        return $value;
    }

    /** Validate one plain-text block and its exact, request-scoped citation IDs. */
    private static function valid_block(mixed $block, array $ids): bool {
        if (!is_array($block) || count($block) !== 2 || !is_string($text = $block['text'] ?? null)
                || trim($text) === '' || strlen($text) > 2048 || !mb_check_encoding($text, 'UTF-8')
                || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text)
                || !is_array($refs = $block['evidenceIds'] ?? null) || !array_is_list($refs) || count($refs) > count($ids)) {
            return false;
        }
        $seen = [];
        foreach ($refs as $id) {
            if (!is_string($id) || !in_array($id, $ids, true) || isset($seen[$id])) {
                return false;
            }
            $seen[$id] = true;
        }
        return true;
    }
}
