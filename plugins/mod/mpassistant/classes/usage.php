<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace mod_mpassistant;

/** Operational metadata separated from restricted conversation data. */
final class usage {
    public const TABLE = 'mpassistant_usage';
    private const RETENTION_DAYS = 365;

    public static function cutoff(?int $now = null): int {
        return ($now ?? time()) - self::RETENTION_DAYS * DAYSECS;
    }

    /** Create one row before the private request, so interrupted requests remain countable. */
    public static function begin(array $access): int {
        global $DB, $USER;
        return $DB->insert_record(self::TABLE, (object) [
            'courseid' => $access['course']->id,
            'assistantid' => $access['instance']->id,
            'cmid' => $access['cm']->id,
            'userid' => $USER->id,
            'ispreview' => (int)activity::is_staff($access['context']),
            'timecreated' => time(),
            'status' => 'pending',
        ]);
    }

    /** Keep only typed, provider-reported counters. Null denotes an unmeasured count. */
    public static function measured(?array $report): array {
        if ($report === null || !array_is_list($report) || count($report) > 260) {
            return ['callsjson' => null, 'inputtokens' => null, 'outputtokens' => null, 'unknowncalls' => null];
        }

        $calls = [];
        $input = null;
        $output = null;
        $unknown = 0;
        foreach ($report as $call) {
            if (!is_array($call) || !in_array($call['kind'] ?? null, ['chat', 'embedding'], true)) {
                return self::measured(null);
            }
            $counts = ['kind' => $call['kind']];
            foreach (['input', 'output'] as $field) {
                $count = $call[$field] ?? null;
                $counts[$field] = is_int($count) && $count >= 0 && $count <= 10000000 ? $count : null;
            }
            if ($counts['input'] !== null) {
                $input = ($input ?? 0) + $counts['input'];
            }
            if ($counts['output'] !== null) {
                $output = ($output ?? 0) + $counts['output'];
            }
            if ($counts['input'] === null || $counts['output'] === null) {
                $unknown++;
            }
            $calls[] = $counts;
        }

        return [
            'callsjson' => json_encode($calls, JSON_THROW_ON_ERROR),
            'inputtokens' => $input,
            'outputtokens' => $output,
            'unknowncalls' => $unknown,
        ];
    }

    public static function finish(int $id, string $status, ?array $report): void {
        global $DB;
        $DB->update_record(self::TABLE, (object)(['id' => $id, 'status' => $status] + self::measured($report)));
    }

    public static function purge_expired(): void {
        global $DB;
        $rows = $DB->get_records_select(self::TABLE, 'timecreated <= ?', [self::cutoff()],
            'timecreated, id', 'id', 0, 250);
        if ($rows) {
            $DB->delete_records_list(self::TABLE, 'id', array_keys($rows));
        }
    }
}
