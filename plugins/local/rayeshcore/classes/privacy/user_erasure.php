<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore\privacy;

use core\lock\lock_config;
use local_rayeshcore\artifact_registry;
use local_rayeshcore\source_lifecycle;
use local_rayeshcore\transcript_publication;
use moodle_exception;
use stdClass;

/** Erases scoped personal data while preserving native academic records. */
final class user_erasure {
    /**
     * Apply the Moodle-approved erasure scope without touching native course content.
     *
     * @param int $courseid approved native course
     * @param int[]|null $userids approved users, or all users in the course
     */
    public static function erase(int $courseid, ?array $userids): void {
        $users = $userids === null ? null : array_fill_keys($userids, true);
        self::locked('local_rayeshcore_job_admission', (string) $courseid, static function () use ($courseid, $users): void {
            self::erase_jobs($courseid, $users);
        });
        self::locked('local_rayeshcore_import', 'legacy_quiz', static function () use ($courseid, $users): void {
            self::erase_artifacts($courseid, $users);
        });
        self::erase_sources($courseid, $users);
    }

    /**
     * Stop reconciliation of erased jobs and persist an atomic opaque cleanup request.
     *
     * @param int $courseid approved native course
     * @param array|null $users selected user IDs as keys
     */
    private static function erase_jobs(int $courseid, ?array $users): void {
        global $DB;

        $jobs = $DB->get_records('local_rayeshcore_jobs', ['courseid' => $courseid], 'id ASC', 'id, userid');
        foreach ($jobs as $job) {
            if (!self::selected($users, $job->userid)) {
                continue;
            }
            self::locked('local_rayeshcore_jobs', (string) $job->id, static function () use ($DB, $courseid, $job): void {
                $current = $DB->get_record('local_rayeshcore_jobs', ['id' => $job->id, 'courseid' => $courseid]);
                if ($current) {
                    self::transaction(static function () use ($DB, $current): void {
                        processing_erasure::enqueue($current);
                        $DB->delete_records('local_rayeshcore_jobs', ['id' => $current->id]);
                    });
                }
            });
        }
    }

    /**
     * Scrub actor-authored metadata, then process exact revisions and their authority under each Artifact lock.
     *
     * @param int $courseid approved native course
     * @param array|null $users selected user IDs as keys
     */
    private static function erase_artifacts(int $courseid, ?array $users): void {
        global $DB;

        $packages = $DB->get_records('local_rayeshcore_packages', ['courseid' => $courseid], 'id ASC', 'id, createdby');
        foreach ($packages as $package) {
            $artifacts = $DB->get_records('local_rayeshcore_artifacts', ['packageid' => $package->id], 'id ASC',
                'id, createdby, legacysessionid');
            foreach ($artifacts as $artifact) {
                self::locked('local_rayeshcore_artifacts', (string) $artifact->id, static function () use ($courseid, $artifact, $users): void {
                    self::transaction(static function () use ($courseid, $artifact, $users): void {
                        self::erase_artifact($courseid, $artifact, $users);
                    });
                });
            }
            if (self::selected($users, $package->createdby)) {
                $DB->update_record('local_rayeshcore_packages', (object) [
                    'id' => $package->id, 'createdby' => 0, 'objective' => null,
                    'name' => get_string('privacy:unattributedpackage', 'local_rayeshcore'),
                ]);
            }
        }
    }

    /**
     * Delete redundant authorship and content, retaining the native publication mapping and revision ordering.
     *
     * @param int $courseid approved native course
     * @param stdClass $artifact exact Artifact secured by its lock
     * @param array|null $users selected user IDs as keys
     */
    private static function erase_artifact(int $courseid, stdClass $artifact, ?array $users): void {
        global $DB;

        $revisions = $DB->get_records('local_rayeshcore_artifact_revs', ['artifactid' => $artifact->id], 'id ASC',
            'id, provenance, createdby');
        foreach ($revisions as $revision) {
            $erased = self::selected($users, $revision->createdby);
            $hasreceipt = $DB->record_exists('local_rayeshcore_publications', ['revisionid' => $revision->id]);
            $approval = $DB->get_record('local_rayeshcore_approvals', ['revisionid' => $revision->id]);
            if ($hasreceipt && ($erased || ($approval && self::selected($users, $approval->approvedby)))) {
                self::retire_staged_publications($courseid, ['revisionid' => $revision->id]);
            }
            if ($approval) {
                $revoke = $erased || self::selected($users, $approval->approvedby);
                if ($revoke) {
                    $DB->delete_records('local_rayeshcore_release_auths', ['approvalid' => $approval->id]);
                    if ($hasreceipt) {
                        $DB->update_record('local_rayeshcore_approvals', (object) [
                            'id' => $approval->id, 'approvedby' => 0, 'contenthash' => '',
                        ]);
                    } else {
                        $DB->delete_records('local_rayeshcore_approvals', ['id' => $approval->id]);
                    }
                } else {
                    $authorizations = $DB->get_records('local_rayeshcore_release_auths', ['approvalid' => $approval->id], 'id ASC',
                        'id, authorizedby, settingshash, settingsjson');
                    foreach ($authorizations as $authorization) {
                        if (self::selected($users, $authorization->authorizedby)) {
                            $settings = json_decode($authorization->settingsjson, true);
                            $key = ($settings['type'] ?? '') === 'transcript'
                                ? transcript_publication::receipt_key($approval->id, $authorization->settingshash)
                                : hash('sha256', 'approved-quiz:' . $approval->id . ':' . $authorization->settingshash);
                            self::retire_staged_publications($courseid, ['revisionid' => $revision->id, 'receiptkey' => $key]);
                            $DB->delete_records('local_rayeshcore_release_auths', ['id' => $authorization->id]);
                        }
                    }
                }
            }
            if (!$erased) {
                continue;
            }
            $DB->update_record('local_rayeshcore_artifact_revs', (object) [
                'id' => $revision->id, 'createdby' => 0, 'payloadjson' => '{}', 'sourcejson' => '[]',
                'contenthash' => hash('sha256', "{}\n[]"),
                'provenance' => $revision->provenance === artifact_registry::LEGACY_PROVENANCE
                    ? artifact_registry::LEGACY_PROVENANCE : artifact_registry::ERASED_PROVENANCE,
            ]);
            if (!$DB->record_exists_select('local_rayeshcore_publications', 'revisionid = ? AND nativecmid IS NOT NULL',
                    [$revision->id])) {
                $DB->delete_records('local_rayeshcore_source_links', ['revisionid' => $revision->id]);
            }
        }
        if (self::selected($users, $artifact->createdby)) {
            $DB->update_record('local_rayeshcore_artifacts', (object) [
                'id' => $artifact->id, 'createdby' => 0, 'title' => $artifact->legacysessionid === null
                    ? get_string('privacy:unattributedartifact', 'local_rayeshcore') : '',
            ]);
        }
    }

    /** Preserve independent native use, or retire the inactive stage under the shared Artifact lock. */
    private static function retire_staged_publications(int $courseid, array $scope): void {
        global $DB;

        $scope += ['status' => 'publishing_hidden'];
        foreach ($DB->get_records('local_rayeshcore_publications', $scope, 'id ASC') as $receipt) {
            $state = match ($receipt->component) {
                'mod_quiz' => class_exists(\local_aiquizgen\quiz_publication::class)
                    ? \local_aiquizgen\quiz_publication::retire_for_privacy($courseid, $receipt) : 'privacy_quarantined',
                'mod_resource' => transcript_publication::retire_for_privacy($courseid, $receipt),
                default => 'privacy_quarantined',
            };
            $update = (object) ['id' => $receipt->id, 'status' => $state, 'nativehash' => null, 'timemodified' => time()];
            if ($state === 'privacy_erased') {
                $update->nativecmid = null;
                $update->nativeinstanceid = null;
            }
            $DB->update_record('local_rayeshcore_publications', $update);
        }
    }

    /**
     * Remove source attribution while retaining course-owned source references used by others or native publications.
     *
     * @param int $courseid approved native course
     * @param array|null $users selected user IDs as keys
     */
    private static function erase_sources(int $courseid, ?array $users): void {
        global $DB;

        $sources = $DB->get_records('local_rayeshcore_source_revs', ['courseid' => $courseid], 'id ASC',
            'id, registeredby, withdrawnby, revisionkey');
        foreach ($sources as $source) {
            if (!self::selected($users, $source->registeredby) && !self::selected($users, $source->withdrawnby)) {
                continue;
            }
            self::locked('local_rayeshcore_sources', $source->revisionkey, static function () use ($courseid, $source, $users): void {
                source_lifecycle::with_lock((int) $source->id, static function () use ($courseid, $source, $users): void {
                    self::erase_source($courseid, (int) $source->id, $users);
                });
            });
        }
    }

    /** Erase one locked Source Revision or detach its attribution if still in course use. */
    private static function erase_source(int $courseid, int $sourceid, ?array $users): void {
        global $DB;

        $row = $DB->get_record('local_rayeshcore_source_revs', ['id' => $sourceid, 'courseid' => $courseid],
            'id, registeredby, withdrawnby, timewithdrawn');
        if (!$row) {
            return;
        }
        $registered = self::selected($users, $row->registeredby);
        $withdrawn = self::selected($users, $row->withdrawnby);
        $referenced = $DB->record_exists('local_rayeshcore_source_links', ['sourceid' => $sourceid])
            || $DB->record_exists('local_rayeshcore_jobs', ['sourceid' => $sourceid]);
        if ($registered && !$referenced && $row->timewithdrawn === null) {
            $DB->delete_records('local_rayeshcore_source_revs', ['id' => $sourceid]);
        } else if ($registered || $withdrawn) {
            $DB->update_record('local_rayeshcore_source_revs', (object) [
                'id' => $sourceid, 'registeredby' => $registered ? 0 : $row->registeredby,
                'withdrawnby' => $withdrawn ? null : $row->withdrawnby,
            ]);
        }
    }

    /** Scope a persisted actor ID to the Moodle-approved subject set. */
    private static function selected(?array $users, int|string|null $actor): bool {
        return $users === null || isset($users[(int) $actor]);
    }

    /** Run a short database operation under a shared Moodle lifecycle lock. */
    private static function locked(string $type, string $key, callable $execute): void {
        $lock = lock_config::get_lock_factory($type)->get_lock($key, 10);
        if (!$lock) {
            throw new moodle_exception('privacy:busy', 'local_rayeshcore');
        }
        try {
            $execute();
        } finally {
            $lock->release();
        }
    }

    /** Commit one local, retryable erasure unit and its dependent changes. */
    private static function transaction(callable $execute): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            $execute();
        } catch (\Exception $exception) {
            $transaction->rollback($exception);
        }
        $transaction->allow_commit();
    }
}
