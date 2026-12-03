<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace mod_rayeshassistant;

/** Course-local File references held apart from the configured active scope. */
final class restore_scope {
    public const TABLE = 'rayeshassistant_candidate';

    /** Export scope as native references that Moodle can remap, with zero for a missing reference. */
    public static function backup_references(int $assistantid, int $courseid): array {
        global $DB;

        $rows = $DB->get_records_sql(
            "SELECT scope.id, cm.id AS sourcecmid
               FROM {rayeshassistant_source} scope
               JOIN {rayeshassistant} a ON a.id = scope.assistantid AND a.course = :courseid
          LEFT JOIN {local_rayeshcore_publications} p ON p.id = scope.publicationid AND p.component = 'mod_resource'
                                                     AND p.status = 'published'
          LEFT JOIN {resource} r ON r.id = p.nativeinstanceid AND r.course = a.course
          LEFT JOIN {modules} m ON m.name = 'resource'
          LEFT JOIN {course_modules} cm ON cm.id = p.nativecmid AND cm.course = a.course AND cm.module = m.id
                                        AND cm.instance = r.id AND cm.deletioninprogress = 0
              WHERE scope.assistantid = :assistantid
           ORDER BY scope.id",
            ['courseid' => $courseid, 'assistantid' => $assistantid],
            0,
            activity::MAX_PUBLICATIONS,
        );
        if ($rows) {
            return array_values(array_map(static fn(\stdClass $row): array => ['sourcecmid' => (int) $row->sourcecmid], $rows));
        }
        $previous = $DB->get_records(self::TABLE, ['assistantid' => $assistantid], 'ordinal', 'id, sourcecmid');
        return array_values(array_map(static fn(\stdClass $row): array => ['sourcecmid' => (int) $row->sourcecmid], $previous));
    }

    /** Persist only native IDs mapped in this restore run, scoped to the destination course. */
    public static function record_candidates(int $courseid, int $assistantid, array $references): void {
        global $DB;

        foreach ($references as $ordinal => $cmid) {
            $candidate = $cmid ? get_coursemodule_from_id('resource', $cmid, $courseid) : null;
            $key = ['assistantid' => $assistantid, 'ordinal' => $ordinal + 1];
            if (!$DB->record_exists(self::TABLE, $key)) {
                $DB->insert_record(self::TABLE, (object) ($key + [
                    'sourcecmid' => $candidate && !$candidate->deletioninprogress ? $candidate->id : null,
                ]));
            }
        }
    }
}
