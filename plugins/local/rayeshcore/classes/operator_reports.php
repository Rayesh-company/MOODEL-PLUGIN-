<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use context_system;
use moodle_exception;

/** Redacted processing and Publication information for system-level operators. */
final class operator_reports {
    /** @var string[] numeric measures on the processing protocol. */
    public const MEASURES = ['queued', 'running', 'expiredLeases', 'awaitingRetry', 'oldestQueuedSeconds', 'admitted24h',
        'attempts24h', 'admissionLimit24h', 'inputBytes24h', 'succeeded24h', 'failed24h', 'cancelled24h', 'quotaRejections24h'];

    /** @var string[] backend processing pools. */
    private const WORKLOADS = ['quiz', 'media', 'assistance'];

    /** @var string[] stable processing failure codes with no provider data. */
    private const FAILURE_CODES = ['invalid_source', 'invalid_configuration', 'unsupported_type', 'insufficient_evidence',
        'result_too_large', 'worker_failed', 'lease_exhausted', 'media_source_invalid', 'media_not_in_fixture'];

    /**
     * Accept only the fields used by the operations view.
     *
     * @param array $response decoded backend response
     * @return array redacted operations snapshot
     */
    public static function validate_processing(array $response): array {
        $enabled = $response['enabledWorkloads'] ?? null;
        $workloads = $response['workloads'] ?? null;
        $failures = $response['failures'] ?? null;
        if (!is_array($enabled) || !array_is_list($enabled) || count($enabled) > count(self::WORKLOADS)
                || !is_array($workloads) || !array_is_list($workloads) || count($workloads) !== count(self::WORKLOADS)
                || !is_array($failures) || !array_is_list($failures) || count($failures) > 20) {
            throw new moodle_exception('processingunavailable', 'local_rayeshcore');
        }
        foreach ($enabled as $workload) {
            if (!in_array($workload, self::WORKLOADS, true)) {
                throw new moodle_exception('processingunavailable', 'local_rayeshcore');
            }
        }
        $metrics = [];
        foreach ($workloads as $row) {
            $workload = $row['workload'] ?? null;
            if (!is_array($row) || !in_array($workload, self::WORKLOADS, true) || isset($metrics[$workload])) {
                throw new moodle_exception('processingunavailable', 'local_rayeshcore');
            }
            $metrics[$workload] = ['workload' => $workload];
            foreach (self::MEASURES as $field) {
                if (!is_int($row[$field] ?? null) || $row[$field] < 0) {
                    throw new moodle_exception('processingunavailable', 'local_rayeshcore');
                }
                $metrics[$workload][$field] = $row[$field];
            }
        }
        $correlations = [];
        foreach ($failures as $row) {
            if (!is_array($row) || !self::backend_id($row['jobId'] ?? null)
                    || !is_string($row['courseId'] ?? null) || !preg_match('/\A[1-9][0-9]{0,18}\z/', $row['courseId'])
                    || !in_array($row['workload'] ?? null, self::WORKLOADS, true)
                    || !in_array($row['code'] ?? null, self::FAILURE_CODES, true)
                    || !is_int($row['attempt'] ?? null) || $row['attempt'] < 1) {
                throw new moodle_exception('processingunavailable', 'local_rayeshcore');
            }
            $correlations[] = array_intersect_key($row, array_flip(['jobId', 'courseId', 'workload', 'code', 'attempt']));
        }
        return ['enabledWorkloads' => $enabled, 'workloads' => array_values($metrics), 'failures' => $correlations];
    }

    /**
     * Read Moodle-derived health even during a processing outage.
     *
     * @param int $courseid optional native course filter
     * @return array redacted Moodle Job, Publication and processing erasure measures
     */
    public static function local_health(int $courseid = 0): array {
        global $DB;

        require_capability('moodle/site:viewreports', context_system::instance());
        $scope = $courseid > 0 ? ['courseid' => $courseid] : [];
        $where = $scope ? 'WHERE courseid = :courseid' : '';
        $states = $DB->get_records_sql(
            "SELECT state, COUNT(*) AS total FROM {local_rayeshcore_jobs} $where GROUP BY state",
            $scope,
        );
        $unresolvedjobs = $DB->count_records_select('local_rayeshcore_jobs',
            'processingorigin IS NULL' . ($scope ? ' AND courseid = :courseid' : ''), $scope);
        $failures = $DB->get_records_sql(
            "SELECT id, courseid, backendid, state, dispatchtries
               FROM {local_rayeshcore_jobs}
              WHERE timemodified > :since AND state IN ('failed', 'stale', 'sourceunavailable', 'originunresolved',
                  'insufficientevidence', 'unsupportedtype')"
                . ($scope ? ' AND courseid = :courseid' : '') . ' ORDER BY timemodified DESC, id DESC',
            $scope + ['since' => time() - DAYSECS],
            0,
            20,
        );
        foreach ($failures as $row) {
            $row->backendid = self::backend_id($row->backendid) ? $row->backendid : null;
        }
        $where = $scope ? 'WHERE p.courseid = :courseid' : '';
        $publications = $DB->get_records_sql(
            "SELECT pub.status, COUNT(*) AS total
               FROM {local_rayeshcore_publications} pub
               JOIN {local_rayeshcore_artifact_revs} r ON r.id = pub.revisionid
               JOIN {local_rayeshcore_artifacts} a ON a.id = r.artifactid
               JOIN {local_rayeshcore_packages} p ON p.id = a.packageid
              $where GROUP BY pub.status",
            $scope,
        );
        $erasure = null;
        if ($courseid <= 0) {
            $counts = $DB->get_record_sql(
                'SELECT COUNT(CASE WHEN timecompleted IS NULL THEN 1 END) AS pending,
                        COUNT(CASE WHEN timecompleted IS NULL AND processingorigin IS NULL THEN 1 END) AS unresolved,
                        COUNT(CASE WHEN timecompleted >= :since THEN 1 END) AS completed
                   FROM {local_rayeshcore_erasure}',
                ['since' => time() - 30 * DAYSECS],
            );
            $erasure = [
                'pending' => (int) $counts->pending,
                'unresolved' => (int) $counts->unresolved,
                'completed' => (int) $counts->completed,
            ];
        }
        return [
            'states' => $states, 'unresolvedjobs' => $unresolvedjobs, 'failures' => $failures,
            'publications' => $publications, 'erasure' => $erasure,
        ];
    }

    /**
     * Validate the operational correlation identifier.
     *
     * @param mixed $value candidate Job UUID
     * @return bool a valid identifier
     */
    private static function backend_id(mixed $value): bool {
        return is_string($value) && (bool) preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $value);
    }
}
