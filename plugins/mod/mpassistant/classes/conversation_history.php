<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace mod_mpassistant;

use stdClass;

final class conversation_history {
    public const TABLE = 'mpassistant_turn';

    public static function remember(
        stdClass $instance,
        string $thread,
        string $question,
        array $response,
        array $scope,
        int $expiresat,
        bool $reviewnotice = false,
    ): void {
        global $DB, $USER;
        $row = self::record($question, $response, $scope);
        $row->assistantid = $instance->id;
        $row->userid = $USER->id;
        $row->thread = $thread;
        $row->timecreated = time();
        $row->usageid = $response['usageid'] ?? null;
        $row->reviewnotice = (int)$reviewnotice;
        $row->expiresat = $expiresat;
        $DB->insert_record(self::TABLE, $row);
    }

    /** Bind dialogue to the instructor's transcript as well as the original file. */
    private static function materials(array $scope): array {
        $versions = [];
        foreach ($scope as $key => $source) {
            $versions[$key] = empty($source['reviewed']) ? $source['revision'] : hash(
                'sha256', json_encode([$source['revision'], $source['reviewed']], JSON_THROW_ON_ERROR));
        }
        ksort($versions);
        return $versions;
    }

    /** Encode a turn and the exact source selection it used, for either learner history or a preview. */
    public static function record(string $question, array $response, array $scope): stdClass {
        return (object)[
            'question' => $question,
            'status' => $response['answer'] === '' ? 'abstain' : 'grounded', 'mode' => 'explain',
            'citationsjson' => json_encode($response['citations'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'answerjson' => json_encode(['answer' => $response['answer'], 'scope' => self::materials($scope),
                'notice' => in_array($response['notice'] ?? '', ['scan_needs_review', 'page_outside_pdf', 'verified_excerpt_only',
                    'provider_unavailable', 'provider_quota'], true)
                    ? $response['notice'] : null],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ];
    }

    /** Invalidate old answers if any material supplied to that turn was withdrawn. */
    public static function replay(stdClass $row, array $scope): ?array {
        $saved = json_decode($row->answerjson, true, flags: JSON_THROW_ON_ERROR);
        $material = self::materials($scope);
        foreach ($saved['scope'] as $key => $revision) {
            if (($material[$key] ?? null) !== $revision) {
                return null;
            }
        }
        $citations = json_decode($row->citationsjson, true, flags: JSON_THROW_ON_ERROR);
        foreach ($citations as $ref) {
            if (($scope[$ref['key']]['revision'] ?? null) !== $ref['revision']) {
                return null;
            }
        }
        ksort($saved['scope']);
        return ['question' => $row->question, 'answer' => $saved['answer'], 'citations' => $citations,
            'materials' => $saved['scope'], 'notice' => $saved['notice'] ?? null, 'timecreated' => (int)($row->timecreated ?? 0)];
    }

    public static function format_turn(stdClass $row, array $scope): ?array {
        $turn = self::replay($row, $scope);
        return $turn ? $turn + [
            'id' => (int)$row->id,
            'rating' => isset($row->feedbackrating) ? (int)$row->feedbackrating : null,
            'comment' => $row->feedbackcomment ?? '',
        ] : null;
    }

    /** A bookmark is independent of the recent thread list and the display window. */
    public static function retained(stdClass $instance, array $scope, int $id): ?array {
        global $DB, $USER;
        $row = $DB->get_record_select(self::TABLE,
            'id = ? AND assistantid = ? AND userid = ? AND expiresat > ?', [$id, $instance->id, $USER->id, time()]);
        if (!$row || !($turn = self::format_turn($row, $scope))) {
            return null;
        }
        return $turn + ['thread' => $row->thread];
    }

    /** A thread can outlive access to all its original materials. Never return their text here. */
    public static function owns_thread(stdClass $instance, string $thread): bool {
        global $DB, $USER;
        return $DB->record_exists_select(self::TABLE,
            'assistantid = ? AND userid = ? AND expiresat > ? AND thread = ?', [$instance->id, $USER->id, time(), $thread]);
    }

    /** Return the newest window, or end the window at a specific bookmarked turn. */
    public static function window(stdClass $instance, array $scope, string $thread, int $target = 0): array {
        global $DB, $USER;
        $filter = 'assistantid = ? AND userid = ? AND expiresat > ? AND thread = ?';
        $params = [$instance->id, $USER->id, time(), $thread];
        if ($target) {
            $filter .= ' AND id <= ?';
            $params[] = $target;
        }
        $rows = $DB->get_records_select(self::TABLE, $filter, $params, 'id DESC', '*', 0, 30);
        $result = [];
        $previous = null;
        foreach (array_reverse($rows) as $row) {
            $turn = self::format_turn($row, $scope);
            if ($turn) {
                $turn['changed'] = $previous !== null && $previous !== $turn['materials'];
                $result[] = $turn;
            }
            $previous = $turn['materials'] ?? false;
        }
        if ($previous === false && $result) {
            $result[array_key_last($result)]['gapafter'] = true;
        }
        return !$target || in_array($target, array_column($result, 'id'), true) ? $result : [];
    }

    /** Never carry earlier material across a change or an inaccessible turn. */
    public static function context(array $history, array $scope): array {
        $materials = self::materials($scope);
        $context = [];
        foreach (array_reverse($history) as $turn) {
            if (!empty($turn['gapafter']) || $turn['materials'] !== $materials) {
                break;
            }
            $context[] = $turn;
            if (!empty($turn['changed']) || count($context) === 6) {
                break;
            }
        }
        return array_reverse($context);
    }

    public static function recent(stdClass $instance, array $scope): array {
        global $DB, $USER;
        $params = [$instance->id, $USER->id, time()];
        $filter = 'assistantid = ? AND userid = ? AND expiresat > ?';
        $threads = $DB->get_records_sql("SELECT thread, MAX(id) AS latest FROM {mpassistant_turn}
            WHERE $filter GROUP BY thread ORDER BY latest DESC", $params, 0, 5);
        $result = [];
        foreach ($threads as $thread) {
            if ($window = self::window($instance, $scope, $thread->thread)) {
                $result[$thread->thread] = $window;
            }
        }
        return $result;
    }

    public static function purge_expired(): void {
        global $DB;

        $rows = $DB->get_records_select(self::TABLE, 'expiresat <= ?', [time()], 'expiresat, id', 'id', 0, 250);
        if ($rows) {
            $DB->delete_records_list(self::TABLE, 'id', array_keys($rows));
        }
    }
}
