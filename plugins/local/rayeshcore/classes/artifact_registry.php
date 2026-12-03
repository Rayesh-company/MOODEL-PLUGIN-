<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use core\lock\lock_config;
use core_text;
use moodle_exception;
use stdClass;

/** Course-scoped Learning Packages and immutable Artifact Revisions. */
final class artifact_registry {
    /** @var string Historical records have no verified source or approval. */
    public const LEGACY_PROVENANCE = 'legacy_unverified';

    /** @var string An erased revision keeps its order and native receipt identity. */
    public const ERASED_PROVENANCE = 'privacy_erased';

    /**
     * Create a Learning Package in an authorized course.
     *
     * @param int $courseid Moodle course ID
     * @param string $name package name
     * @param string $objective learning objective
     * @return stdClass package record
     */
    public static function create_package(int $courseid, string $name, string $objective = ''): stdClass {
        global $DB, $USER;

        self::require_write($courseid);
        $package = (object) [
            'courseid' => $courseid,
            'name' => self::validate_title($name),
            'objective' => trim($objective),
            'createdby' => $USER->id,
            'timecreated' => time(),
        ];
        $package->id = $DB->insert_record('local_rayeshcore_packages', $package);
        return $package;
    }

    /**
     * Read a Learning Package in the requested course.
     *
     * @param int $courseid Moodle course ID
     * @param int $packageid Learning Package ID
     * @return stdClass package record
     */
    public static function get_package(int $courseid, int $packageid): stdClass {
        global $DB;

        studio_access::require_course($courseid);
        $package = $DB->get_record('local_rayeshcore_packages', ['id' => $packageid, 'courseid' => $courseid]);
        if (!$package) {
            throw new moodle_exception('artifactunavailable', 'local_rayeshcore');
        }
        return $package;
    }

    /**
     * Create an Artifact in a course Learning Package.
     *
     * @param int $courseid Moodle course ID
     * @param int $packageid Learning Package ID
     * @param string $kind feature key
     * @param string $title Artifact title
     * @return stdClass Artifact record
     */
    public static function create_artifact(int $courseid, int $packageid, string $kind, string $title): stdClass {
        global $DB, $USER;

        self::require_write($courseid);
        self::get_package($courseid, $packageid);
        if (!preg_match('/\A[a-z][a-z0-9_]{0,39}\z/D', $kind)) {
            throw new moodle_exception('artifactinvalid', 'local_rayeshcore');
        }
        $artifact = (object) [
            'packageid' => $packageid,
            'kind' => $kind,
            'title' => self::validate_title($title),
            'createdby' => $USER->id,
            'timecreated' => time(),
        ];
        $artifact->id = $DB->insert_record('local_rayeshcore_artifacts', $artifact);
        return $artifact;
    }

    /**
     * Append a revision while retaining previous payloads and Source Revision identities.
     *
     * @param int $courseid Moodle course ID
     * @param int $artifactid Artifact ID
     * @param array $payload revision content
     * @param int[] $sourcerevisionids Source Revisions contributing to the content
     * @param int|null $expectedlatest revision on which the edit is based, when required
     * @return stdClass Artifact Revision record
     */
    public static function add_revision(
        int $courseid,
        int $artifactid,
        array $payload,
        array $sourcerevisionids = [],
        ?int $expectedlatest = null,
    ): stdClass {
        global $DB, $USER;

        self::require_write($courseid);
        $lock = lock_config::get_lock_factory('local_rayeshcore_artifacts')->get_lock((string) $artifactid, 10);
        if (!$lock) {
            throw new moodle_exception('artifactbusy', 'local_rayeshcore');
        }
        try {
            $artifact = $DB->get_record_sql(
                'SELECT a.id, a.legacysessionid
                   FROM {local_rayeshcore_artifacts} a
                   JOIN {local_rayeshcore_packages} p ON p.id = a.packageid
                  WHERE a.id = :artifactid AND p.courseid = :courseid',
                ['artifactid' => $artifactid, 'courseid' => $courseid],
            );
            if (!$artifact || $artifact->legacysessionid !== null) {
                throw new moodle_exception('artifactunavailable', 'local_rayeshcore');
            }

            $revisions = $DB->get_records(
                'local_rayeshcore_artifact_revs',
                ['artifactid' => $artifactid],
                'revisionno DESC',
                'id, revisionno',
                0,
                1,
            );
            $previous = reset($revisions);
            if ($expectedlatest !== null && (!$previous || (int) $previous->id !== $expectedlatest)) {
                throw new moodle_exception('draftedit_conflict', 'local_rayeshcore');
            }

            foreach ($sourcerevisionids as $sourceid) {
                if (!is_int($sourceid) || $sourceid <= 0) {
                    throw new moodle_exception('artifactinvalid', 'local_rayeshcore');
                }
            }
            $sourcerevisionids = array_values(array_unique($sourcerevisionids));
            return source_lifecycle::with_locks($sourcerevisionids, static function () use (
                $DB, $USER, $courseid, $artifactid, $previous, $payload, $sourcerevisionids
            ): stdClass {
                foreach ($sourcerevisionids as $sourceid) {
                    source_registry::resolve($courseid, $sourceid);
                }
                $revision = self::revision_record(
                    $artifactid,
                    (int) ($previous->revisionno ?? 0) + 1,
                    $payload,
                    $sourcerevisionids,
                    $sourcerevisionids ? 'source_linked' : 'no_sources',
                    (int) $USER->id,
                    time(),
                );
                $transaction = $DB->start_delegated_transaction();
                try {
                    $revision->id = $DB->insert_record('local_rayeshcore_artifact_revs', $revision);
                    foreach ($sourcerevisionids as $sourceid) {
                        $DB->insert_record('local_rayeshcore_source_links', ['sourceid' => $sourceid, 'revisionid' => $revision->id]);
                    }
                    $transaction->allow_commit();
                } catch (\Throwable $exception) {
                    $transaction->rollback($exception);
                }
                return $revision;
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * Read a revision by exact identity, subject to current course and historical quiz access.
     *
     * @param int $courseid Moodle course ID
     * @param int $revisionid Artifact Revision ID
     * @return stdClass revision record
     */
    public static function get_revision(int $courseid, int $revisionid): stdClass {
        global $DB;

        studio_access::require_course($courseid);
        $revision = $DB->get_record_sql(
            'SELECT r.*
               FROM {local_rayeshcore_artifact_revs} r
               JOIN {local_rayeshcore_artifacts} a ON a.id = r.artifactid
               JOIN {local_rayeshcore_packages} p ON p.id = a.packageid
              WHERE r.id = :revisionid AND p.courseid = :courseid',
            ['revisionid' => $revisionid, 'courseid' => $courseid],
        );
        if (!$revision || $revision->provenance === self::ERASED_PROVENANCE) {
            throw new moodle_exception('artifactunavailable', 'local_rayeshcore');
        }
        if ($revision->provenance === self::LEGACY_PROVENANCE) {
            $publication = $DB->get_record('local_rayeshcore_publications', [
                'revisionid' => $revisionid,
                'status' => self::LEGACY_PROVENANCE,
            ]);
            if (!$publication || !self::can_view_native_quiz($courseid, $publication)) {
                throw new moodle_exception('artifactunavailable', 'local_rayeshcore');
            }
        }
        return $revision;
    }

    /**
     * List imported assessments the current Studio actor can view in Moodle.
     *
     * @param int $courseid Moodle course ID
     * @return stdClass[] native quiz links, newest first
     */
    public static function legacy_history(int $courseid): array {
        global $DB;

        studio_access::require_course($courseid);
        $records = $DB->get_records_sql(
            'SELECT pub.*, a.title
               FROM {local_rayeshcore_publications} pub
               JOIN {local_rayeshcore_artifact_revs} r ON r.id = pub.revisionid
               JOIN {local_rayeshcore_artifacts} a ON a.id = r.artifactid
               JOIN {local_rayeshcore_packages} p ON p.id = a.packageid
              WHERE p.courseid = :courseid AND pub.status = :status
           ORDER BY pub.timecreated DESC, pub.id DESC',
            ['courseid' => $courseid, 'status' => self::LEGACY_PROVENANCE],
        );
        $history = [];
        foreach ($records as $record) {
            if (self::can_view_native_quiz($courseid, $record)) {
                if ($record->title === '') {
                    $record->title = get_fast_modinfo($courseid)->get_cm($record->nativecmid)->name;
                }
                $history[] = $record;
            }
        }
        return $history;
    }

    /**
     * Prepare an immutable revision. The upgrade importer supplies historical provenance explicitly.
     *
     * @internal For the Artifact Registry and upgrade importer only.
     * @param int $artifactid Artifact ID
     * @param int $revisionno ordinal inside the Artifact
     * @param array $payload revision content
     * @param int[] $sourceids Source Revision IDs
     * @param string $provenance provenance status
     * @param int $actorid creating Moodle user
     * @param int $created creation timestamp
     * @return stdClass revision record
     */
    public static function revision_record(
        int $artifactid,
        int $revisionno,
        array $payload,
        array $sourceids,
        string $provenance,
        int $actorid,
        int $created,
    ): stdClass {
        try {
            $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $sources = json_encode($sourceids, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new moodle_exception('artifactinvalid', 'local_rayeshcore');
        }
        return (object) [
            'artifactid' => $artifactid,
            'revisionno' => $revisionno,
            'payloadjson' => $encoded,
            'sourcejson' => $sources,
            'contenthash' => hash('sha256', $encoded . "\n" . $sources),
            'provenance' => $provenance,
            'createdby' => $actorid,
            'timecreated' => $created,
        ];
    }

    /**
     * Check current access and native identity before exposing a historical publication.
     *
     * @param int $courseid Moodle course ID
     * @param stdClass $publication historical receipt
     * @return bool
     */
    private static function can_view_native_quiz(int $courseid, stdClass $publication): bool {
        $module = get_fast_modinfo($courseid)->get_cms()[(int) $publication->nativecmid] ?? null;
        return $publication->component === 'mod_quiz'
            && $module && $module->modname === 'quiz'
            && (int) $module->instance === (int) $publication->nativeinstanceid
            && $module->uservisible && !$module->deletioninprogress
            && has_capability('mod/quiz:view', $module->context);
    }

    /**
     * Require Studio access and Artifact write authority.
     *
     * @param int $courseid Moodle course ID
     */
    private static function require_write(int $courseid): void {
        require_capability('local/rayeshcore:manageartifacts', studio_access::require_course($courseid));
    }

    /**
     * Validate a title against the stored schema.
     *
     * @param string $title provided title
     * @return string normalized title
     */
    private static function validate_title(string $title): string {
        $title = trim($title);
        if ($title === '' || core_text::strlen($title) > 255) {
            throw new moodle_exception('artifactinvalid', 'local_rayeshcore');
        }
        return $title;
    }
}
