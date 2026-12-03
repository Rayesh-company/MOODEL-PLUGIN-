<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use context_course;
use core\lock\lock_config;
use moodle_exception;
use stdClass;

/** Records Source Revision withdrawal and tracks its downstream Moodle identities. */
final class source_lifecycle {
    public const MANUAL = 'manual';
    public const REPLACED = 'replaced';
    public const RESTRICTED = 'restricted';
    public const DELETED = 'deleted';

    /** @var array<int, true> Source locks already held by this request. */
    private static array $heldsources = [];

    /**
     * Require an authorized course administrator for source withdrawal and its impact.
     *
     * @param int $courseid current course
     * @return context_course
     */
    public static function require_manage(int $courseid): context_course {
        $context = studio_access::require_course($courseid);
        require_capability('local/rayeshcore:withdrawsources', $context);
        return $context;
    }

    /**
     * Permanently retire a revision from new use while retaining academic history.
     *
     * @param int $courseid current course
     * @param int $sourceid exact Source Revision
     * @return string recorded reason
     */
    public static function withdraw(int $courseid, int $sourceid): string {
        global $USER;

        self::require_manage($courseid);
        self::get_source($courseid, $sourceid);
        return self::tombstone($sourceid, self::MANUAL, (int) $USER->id);
    }

    /**
     * Serialize deliberate withdrawal with any short local transition consuming a source.
     *
     * @param int $sourceid exact Source Revision
     * @param callable $action operation guarded by the source lock
     * @param int $timeout seconds to wait
     * @return mixed
     */
    public static function with_lock(int $sourceid, callable $action, int $timeout = 10): mixed {
        return self::with_locks([$sourceid], $action, $timeout);
    }

    /**
     * Lock all sources in order so an Artifact Revision can bind an exact set safely.
     *
     * @param int[] $sourceids exact Source Revisions
     * @param callable $action operation guarded by every source lock
     * @param int $timeout seconds to wait for each lock
     * @return mixed
     */
    public static function with_locks(array $sourceids, callable $action, int $timeout = 10): mixed {
        $factory = lock_config::get_lock_factory('local_rayeshcore_source_use');
        sort($sourceids, SORT_NUMERIC);
        $locks = [];
        try {
            foreach ($sourceids as $sourceid) {
                if (isset(self::$heldsources[$sourceid])) {
                    continue;
                }
                if (self::$heldsources && $sourceid < max(array_keys(self::$heldsources))) {
                    throw new \coding_exception('Acquire Source Revision locks in increasing ID order.');
                }
                $lock = $factory->get_lock((string) $sourceid, $timeout);
                if (!$lock) {
                    throw new moodle_exception('sourcebusy', 'local_rayeshcore');
                }
                $locks[$sourceid] = $lock;
                self::$heldsources[$sourceid] = true;
            }
            return $action();
        } finally {
            foreach (array_reverse($locks, true) as $sourceid => $lock) {
                unset(self::$heldsources[$sourceid]);
                $lock->release();
            }
        }
    }

    /**
     * Recheck eligible native state for internal reconciliation and processing cancellation.
     *
     * @internal Trust scoped IDs taken from Moodle records, never directly from a browser.
     * @param int $courseid current course
     * @param int $sourceid exact Source Revision
     * @return string|null current persisted withdrawal reason
     */
    public static function withdrawal_reason(int $courseid, int $sourceid): ?string {
        $source = self::get_source($courseid, $sourceid);
        return self::recheck($source);
    }

    /**
     * Keep the first cause and timestamp, even when native updates and a manual action race.
     *
     * @internal
     * @param int $sourceid stored Source Revision ID
     * @param string $reason first withdrawal cause
     * @param int|null $actor deliberate withdrawal actor
     * @return string persisted cause
     */
    public static function tombstone(int $sourceid, string $reason, ?int $actor = null): string {
        global $DB;

        return self::with_lock($sourceid, static function () use ($DB, $sourceid, $reason, $actor): string {
            $DB->execute(
                'UPDATE {local_rayeshcore_source_revs}
                    SET timewithdrawn = :timewithdrawn, withdrawnreason = :reason, withdrawnby = :actor
                  WHERE id = :sourceid AND timewithdrawn IS NULL',
                ['timewithdrawn' => time(), 'reason' => $reason, 'actor' => $actor, 'sourceid' => $sourceid],
            );
            return $DB->get_field('local_rayeshcore_source_revs', 'withdrawnreason', ['id' => $sourceid], MUST_EXIST);
        });
    }

    /**
     * Reconcile a bounded set after native course changes.
     *
     * @param int $courseid course of the native event
     * @param int|null $cmid changed course module, when applicable
     */
    public static function reconcile_course(int $courseid, ?int $cmid = null): void {
        $where = 'timewithdrawn IS NULL AND courseid = :courseid';
        $parameters = ['courseid' => $courseid];
        if ($cmid !== null) {
            $where .= ' AND cmid = :cmid';
            $parameters['cmid'] = $cmid;
        }
        self::reconcile($where, $parameters);
    }

    /**
     * Reconcile the least recently checked current revisions.
     */
    public static function run_pending(): void {
        self::reconcile('timewithdrawn IS NULL AND timechecked <= :cutoff', ['cutoff' => time() - MINSECS]);
    }

    /**
     * List Source Revision metadata in the current course.
     *
     * @param int $courseid current course
     * @param int $offset first displayed row
     * @param int $limit maximum displayed rows
     * @return array{records:array, total:int}
     */
    public static function list_course(int $courseid, int $offset, int $limit): array {
        global $DB;

        self::require_manage($courseid);
        $scope = ['courseid' => $courseid];
        $records = $DB->get_records(
            'local_rayeshcore_source_revs',
            $scope,
            'id DESC',
            'id, cmid, filename, timecreated, timewithdrawn, withdrawnreason',
            $offset,
            $limit,
        );
        return [
            'records' => array_map(static fn(stdClass $source): stdClass => self::scope_metadata($courseid, $source), $records),
            'total' => $DB->count_records('local_rayeshcore_source_revs', $scope),
        ];
    }

    /**
     * Read course-scoped impact for a source without returning its content or generated drafts.
     *
     * @param int $courseid current course
     * @param int $sourceid exact Source Revision
     * @param int $offset first displayed row of each group
     * @param int $limit maximum displayed rows of each group
     * @return array
     */
    public static function impact(int $courseid, int $sourceid, int $offset, int $limit): array {
        global $DB;

        self::require_manage($courseid);
        $source = self::get_source($courseid, $sourceid);
        self::recheck($source);
        $source = $DB->get_record('local_rayeshcore_source_revs', ['id' => $sourceid, 'courseid' => $courseid],
            'id, cmid, filename, timecreated, timewithdrawn, withdrawnreason, withdrawnby', MUST_EXIST);
        $parameters = ['courseid' => $courseid, 'sourceid' => $sourceid];
        $scope = '   FROM {local_rayeshcore_source_links} l
                     JOIN {local_rayeshcore_artifact_revs} r ON r.id = l.revisionid
                     JOIN {local_rayeshcore_artifacts} a ON a.id = r.artifactid
                     JOIN {local_rayeshcore_packages} p ON p.id = a.packageid';
        $where = '  WHERE l.sourceid = :sourceid AND p.courseid = :courseid';
        $publicationscope = $scope . ' JOIN {local_rayeshcore_publications} pub ON pub.revisionid = r.id';
        return [
            'source' => self::scope_metadata($courseid, $source),
            'jobs' => $DB->get_records('local_rayeshcore_jobs', $parameters, 'id DESC', 'id, state, backendid', $offset, $limit),
            'revisions' => $DB->get_records_sql(
                'SELECT r.id, r.revisionno ' . $scope . $where . ' ORDER BY r.id DESC',
                $parameters,
                $offset,
                $limit,
            ),
            'publications' => $DB->get_records_sql(
                'SELECT pub.id, pub.revisionid, pub.status, pub.nativecmid ' . $publicationscope . $where . ' ORDER BY pub.id DESC',
                $parameters,
                $offset,
                $limit,
            ),
            'totals' => [
                'jobs' => $DB->count_records('local_rayeshcore_jobs', $parameters),
                'revisions' => $DB->count_records_sql('SELECT COUNT(1) ' . $scope . $where, $parameters),
                'publications' => $DB->count_records_sql('SELECT COUNT(1) ' . $publicationscope . $where, $parameters),
            ],
        ];
    }

    /**
     * Share identifiers with withdrawal managers and filenames only under current native viewing rights.
     *
     * @param int $courseid current course
     * @param stdClass $source explicitly selected source metadata fields
     * @return stdClass
     */
    private static function scope_metadata(int $courseid, stdClass $source): stdClass {
        if ($source->timewithdrawn !== null || !source_registry::can_identify($courseid, (int) $source->cmid)) {
            $source->filename = null;
        }
        unset($source->cmid);
        return $source;
    }

    /**
     * Load the exact Source Revision in the current course.
     *
     * @param int $courseid current course
     * @param int $sourceid recorded Source Revision ID
     * @return stdClass
     */
    private static function get_source(int $courseid, int $sourceid): stdClass {
        global $DB;

        $source = $DB->get_record('local_rayeshcore_source_revs', ['id' => $sourceid, 'courseid' => $courseid]);
        if (!$source) {
            throw new moodle_exception('sourceunavailable', 'local_rayeshcore');
        }
        return $source;
    }

    /**
     * Record changed native eligibility without impersonating a teacher.
     *
     * @param stdClass $source exact Source Revision
     * @param int $timeout seconds to wait for a lock
     * @return string|null
     */
    private static function recheck(stdClass $source, int $timeout = 10): ?string {
        if ($source->timewithdrawn !== null) {
            return $source->withdrawnreason;
        }
        $sourceid = (int) $source->id;
        return self::with_lock($sourceid, static function () use ($sourceid, $source): ?string {
            $current = self::get_source((int) $source->courseid, $sourceid);
            if ($current->timewithdrawn !== null) {
                return $current->withdrawnreason;
            }
            [, $reason] = source_registry::inspect_revision($current);
            return $reason === null ? null : self::tombstone($sourceid, $reason);
        }, $timeout);
    }

    /**
     * Apply the live native policy to a bounded group of matching revisions.
     *
     * @param string $select constant SQL conditions
     * @param array $parameters parameters for the conditions
     */
    private static function reconcile(string $select, array $parameters): void {
        global $DB;

        $revisions = $DB->get_records_select(
            'local_rayeshcore_source_revs', $select, $parameters, 'timechecked ASC, id ASC', '*', 0, 100,
        );
        foreach ($revisions as $revision) {
            try {
                self::recheck($revision, 0);
            } catch (moodle_exception $exception) {
                if (in_array($exception->errorcode, ['sourcebusy', 'sourceunavailable'], true)) {
                    continue;
                }
                throw $exception;
            }
            $DB->set_field('local_rayeshcore_source_revs', 'timechecked', time(), ['id' => $revision->id]);
        }
    }
}
