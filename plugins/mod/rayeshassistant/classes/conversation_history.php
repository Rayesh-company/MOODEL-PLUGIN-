<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace mod_rayeshassistant;

use core\lock\lock_config;
use local_aiquizgen\assistant_clarification;
use local_rayeshcore\course_knowledge;
use stdClass;

/** Keeps one private, expiring conversation per learner and native Assistant activity. */
final class conversation_history {
    public const TABLE = 'rayeshassistant_turn';
    private const PAGE_SIZE = 30;
    private const SAVED_STATUSES = ['grounded', 'general', 'clarify', 'abstain'];

    /** Serialize history writes with changes to retention and native instance removal. */
    public static function with_retention_lock(int $assistantid, callable $action): mixed {
        $lock = lock_config::get_lock_factory('mod_rayeshassistant_history')->get_lock((string) $assistantid, 10);
        if (!$lock) {
            throw new \moodle_exception('historybusy', 'mod_rayeshassistant');
        }
        try {
            return $action();
        } finally {
            $lock->release();
        }
    }

    /**
     * Store the learner's own question and anchor identities, without duplicating source text.
     *
     * @param int $cmid Moodle Assistant course-module ID
     * @param string $question learner's own validated text
     * @param array $response authorized answer before rendering
     */
    public static function remember(int $cmid, string $question, array $response): void {
        global $DB, $USER;

        if (isset($response['generated']) || !in_array($response['status'], self::SAVED_STATUSES, true)) {
            return;
        }
        $access = activity::require_view($cmid);
        self::with_retention_lock((int) $access['instance']->id, static function () use ($DB, $USER, $cmid, $question, $response): void {
            $instance = activity::require_view($cmid)['instance'];
            if (!(int) $instance->retentiondays || $instance->mode !== $response['mode']) {
                return;
            }
            $response = answer::release_buffered($cmid, $response);
            if (!in_array($response['status'], self::SAVED_STATUSES, true)) {
                return;
            }
            $keys = array_flip(['publicationId', 'artifactRevisionId', 'sourceRevisionId', 'fingerprint', 'startMs', 'endMs',
                'page', 'paragraph', 'language']);
            $anchors = array_map(static fn(array $citation): array => array_intersect_key($citation, $keys), $response['citations']);
            $saved = array_intersect_key($response, array_flip(['answer', 'general', 'clarification']));
            if (isset($saved['clarification'])) {
                $saved['clarification'] = assistant_clarification::normalize($saved['clarification']);
            }
            $DB->insert_record(self::TABLE, (object) [
                'assistantid' => $instance->id, 'userid' => $USER->id, 'question' => trim($question),
                'status' => $response['status'], 'mode' => $response['mode'],
                'citationsjson' => json_encode($anchors, JSON_THROW_ON_ERROR),
                'answerjson' => json_encode($saved, JSON_THROW_ON_ERROR),
                'timecreated' => time(),
            ]);
        });
    }

    /** Return bounded learner-owned history using current source and assessment authority. */
    public static function read(int $cmid): array {
        global $DB, $USER;

        $access = activity::require_view($cmid);
        $instance = $access['instance'];
        $days = (int) $instance->retentiondays;
        if (!$days || assessment_policy::blocks((int) $access['course']->id)) {
            return [];
        }
        $filter = 'assistantid = ? AND userid = ? AND timecreated > ?';
        $params = [$instance->id, $USER->id, time() - $days * DAYSECS];
        if ($instance->mode === 'hints') {
            $filter .= ' AND mode = ?';
            $params[] = 'hints';
        }
        $turns = $DB->get_records_select(self::TABLE, $filter, $params, 'timecreated DESC, id DESC', '*', 0, self::PAGE_SIZE);
        $scope = activity::publication_ids((int) $instance->id);
        $anchors = [];
        foreach ($turns as $turn) {
            if (in_array($turn->status, self::SAVED_STATUSES, true)) {
                $anchors[$turn->id] = json_decode($turn->citationsjson, true, flags: JSON_THROW_ON_ERROR);
            }
        }
        $verified = $anchors ? course_knowledge::reauthorize_history((int) $access['course']->id, $anchors, $scope) : [];
        $results = [];
        foreach ($turns as $turn) {
            $results[] = self::replay($turn, $verified[$turn->id] ?? [], $anchors[$turn->id] ?? []);
        }
        $access = activity::refresh_view($cmid);
        if (!$access || $access['instance']->mode !== $instance->mode || (int) $access['instance']->retentiondays !== $days
                || activity::publication_ids((int) $access['instance']->id) !== $scope
                || assessment_policy::blocks((int) $access['course']->id)) {
            return [];
        }
        return $results;
    }

    /** Purge stale or disabled history in a bounded retention pass. */
    public static function purge_expired(): void {
        global $DB;

        $rows = $DB->get_records_sql(
            'SELECT t.id
               FROM {rayeshassistant_turn} t
          LEFT JOIN {rayeshassistant} a ON a.id = t.assistantid
              WHERE a.id IS NULL OR a.retentiondays = 0 OR t.timecreated <= :now - a.retentiondays * :day
           ORDER BY t.timecreated ASC, t.id ASC',
            ['now' => time(), 'day' => DAYSECS],
            0,
            250,
        );
        if ($rows) {
            $DB->delete_records_list(self::TABLE, 'id', array_keys($rows));
        }
    }

    /** Materialize a safe current outcome from one owned turn. */
    private static function replay(stdClass $turn, array $citations, array $anchors): array {
        $authorized = count($citations) === count($anchors)
            && ($turn->status !== 'grounded' || $citations);
        if (!$authorized || !in_array($turn->status, self::SAVED_STATUSES, true)) {
            $response = answer::outcome('historyrestricted', $turn->mode);
        } else {
            $response = ['status' => $turn->status, 'mode' => $turn->mode, 'citations' => $citations];
            $saved = json_decode($turn->answerjson ?? '{}', true);
            foreach (['answer', 'general'] as $field) {
                if (is_string($saved[$field] ?? null) && trim($saved[$field]) !== '') {
                    $response[$field] = $saved[$field];
                }
            }
            $clarification = assistant_clarification::normalize($saved['clarification'] ?? null);
            if ($clarification !== '') {
                $response['clarification'] = $clarification;
            }
        }
        return ['question' => $turn->question, 'timecreated' => $turn->timecreated, 'response' => $response];
    }
}
