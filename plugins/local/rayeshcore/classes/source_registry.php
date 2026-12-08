<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use cm_info;
use core\lock\lock_config;
use moodle_exception;
use stdClass;
use stored_file;

/**
 * Resolves and registers immutable revisions of local Moodle File resources.
 */
final class source_registry {
    /** @var string Purpose allowed for this registry. */
    private const PURPOSE = 'teacher_generation';

    /** @var string Registered revisions remain restricted to authorized teaching staff. */
    private const CLASSIFICATION = 'teacher_only';

    /**
     * Lists visible File resources the current actor may register.
     *
     * @param int $courseid Moodle course ID.
     * @return array
     */
    public static function list_resources(int $courseid): array {
        global $DB;

        studio_access::require_course($courseid);
        $registered = [];
        foreach ($DB->get_records('local_rayeshcore_source_revs', [
            'courseid' => $courseid,
            'purpose' => self::PURPOSE,
        ], '', 'id, cmid, filepath, filename, nativehash, fingerprint, timewithdrawn') as $revision) {
            $registered[$revision->cmid][$revision->filepath][$revision->filename][$revision->nativehash] = $revision;
        }

        $resources = [];
        foreach (get_fast_modinfo($courseid)->get_instances_of('resource') as $cm) {
            if (!self::actor_can_ingest($cm)) {
                continue;
            }
            [$files] = self::inspect_module($cm);
            foreach ($files as $file) {
                $revisions = $registered[$cm->id][$file->get_filepath()][$file->get_filename()] ?? [];
                $revision = $revisions[$file->get_contenthash()] ?? null;
                if (!empty($revision->timewithdrawn)) {
                    continue;
                }
                $revisionid = $revision ? (int) $revision->id : null;
                $state = $revisionid !== null ? 'registered' : ($revisions ? 'changed' : 'available');
                $resources[] = [
                    'cmid' => (int) $cm->id,
                    'name' => $cm->name,
                    'fileid' => (int) $file->get_id(),
                    'filename' => $file->get_filename(),
                    'mimetype' => $file->get_mimetype(),
                    'filesize' => (int) $file->get_filesize(),
                    'fingerprint' => $revision->fingerprint ?? null,
                    'revisionid' => $revisionid,
                    'state' => $state,
                ];
            }
        }
        return $resources;
    }

    /**
     * Registers the selected current File revision and returns its stored metadata.
     *
     * @param int $courseid Moodle course ID.
     * @param int $cmid Selected course module ID.
     * @param int $fileid Browser-provided selection hint.
     * @param string|null $expectedfingerprint optional exact fingerprint from a restored mapping.
     * @return stdClass
     */
    public static function register(int $courseid, int $cmid, int $fileid, ?string $expectedfingerprint = null): stdClass {
        global $DB, $USER;

        studio_access::require_course($courseid);
        $file = self::file_for_module($courseid, $cmid, $fileid);
        $fingerprint = self::fingerprint($file);
        if ($expectedfingerprint !== null && !hash_equals($expectedfingerprint, $fingerprint)) {
            throw new moodle_exception('sourcechanged', 'local_rayeshcore');
        }
        $revisionkey = hash('sha256', $file->get_pathnamehash() . $fingerprint . self::PURPOSE);
        $factory = lock_config::get_lock_factory('local_rayeshcore_sources');
        $lock = $factory->get_lock($revisionkey, 10);
        if (!$lock) {
            throw new moodle_exception('sourcebusy', 'local_rayeshcore');
        }

        try {
            $current = self::file_for_module($courseid, $cmid, $fileid);
            if ((int) $current->get_id() !== $fileid || $current->get_contenthash() !== $file->get_contenthash()) {
                throw new moodle_exception('sourcechanged', 'local_rayeshcore');
            }
            restore_links::require_source_available($courseid, $cmid, $current, $fingerprint);
            $existing = $DB->get_record('local_rayeshcore_source_revs', ['revisionkey' => $revisionkey]);
            if ($existing) {
                if ($existing->timewithdrawn !== null) {
                    self::throw_withdrawal($existing->withdrawnreason);
                }
                return $existing;
            }

            $revision = (object) [
                'courseid' => $courseid,
                'cmid' => $cmid,
                'contextid' => $file->get_contextid(),
                'component' => $file->get_component(),
                'filearea' => $file->get_filearea(),
                'itemid' => $file->get_itemid(),
                'filepath' => $file->get_filepath(),
                'filename' => $file->get_filename(),
                'nativehash' => $file->get_contenthash(),
                'fingerprint' => $fingerprint,
                'revisionkey' => $revisionkey,
                'mimetype' => $file->get_mimetype(),
                'filesize' => $file->get_filesize(),
                'purpose' => self::PURPOSE,
                'classification' => self::CLASSIFICATION,
                'coverage' => 'not_extracted',
                'registeredby' => $USER->id,
                'timecreated' => time(),
                'timechecked' => time(),
            ];
            $revision->id = $DB->insert_record('local_rayeshcore_source_revs', $revision);
            return $revision;
        } finally {
            $lock->release();
        }
    }

    /**
     * Resolves the exact registered bytes using the current Moodle actor and course context.
     *
     * @param int $courseid Moodle course ID.
     * @param int $revisionid Registered Source Revision ID.
     * @return stored_file
     */
    public static function resolve(int $courseid, int $revisionid): stored_file {
        global $DB;

        studio_access::require_course($courseid);
        $revision = $DB->get_record('local_rayeshcore_source_revs', [
            'id' => $revisionid,
            'courseid' => $courseid,
            'purpose' => self::PURPOSE,
            'classification' => self::CLASSIFICATION,
        ]);
        if (!$revision) {
            throw new moodle_exception('sourceunavailable', 'local_rayeshcore');
        }

        if ($revision->timewithdrawn !== null) {
            self::throw_withdrawal($revision->withdrawnreason);
        }
        $cm = get_fast_modinfo($courseid)->get_cms()[$revision->cmid] ?? null;
        if ($cm && !self::actor_can_ingest($cm)) {
            throw new moodle_exception('sourceunavailable', 'local_rayeshcore');
        }
        [$file, $reason] = self::inspect_revision($revision, $cm);
        if ($file && !hash_equals($revision->fingerprint, self::fingerprint($file))) {
            $reason = source_lifecycle::REPLACED;
        }
        if ($reason !== null) {
            self::throw_withdrawal(source_lifecycle::tombstone((int) $revision->id, $reason));
        }
        $withdrawnreason = $DB->get_field('local_rayeshcore_source_revs', 'withdrawnreason', ['id' => $revisionid], MUST_EXIST);
        if ($withdrawnreason !== null) {
            self::throw_withdrawal($withdrawnreason);
        }
        return $file;
    }

    /**
     * Read current native eligibility for a stored revision without impersonating a user.
     *
     * @internal For Source Lifecycle and the actor-authorized resolver.
     * @param stdClass $revision recorded Source Revision
     * @param cm_info|null $cm current resource if already loaded in the course
     * @return array{0: ?stored_file, 1: ?string}
     */
    public static function inspect_revision(stdClass $revision, ?cm_info $cm = null): array {
        global $DB;

        if (!$cm) {
            if (!$DB->record_exists('course_modules', ['id' => $revision->cmid, 'course' => $revision->courseid])) {
                return [null, source_lifecycle::DELETED];
            }
            $cm = get_fast_modinfo((int) $revision->courseid, -1)->get_cms()[$revision->cmid] ?? null;
        }
        [$files, $reason] = self::inspect_module($cm);
        foreach ($files as $file) {
            if ((int) $file->get_contextid() === (int) $revision->contextid
                    && $file->get_component() === $revision->component && $file->get_filearea() === $revision->filearea
                    && (int) $file->get_itemid() === (int) $revision->itemid && $file->get_filepath() === $revision->filepath
                    && $file->get_filename() === $revision->filename && hash_equals($revision->nativehash, $file->get_contenthash())) {
                return [$file, null];
            }
        }
        return [null, $reason ?? source_lifecycle::REPLACED];
    }

    /**
     * Selects the module in the requested course and resolves its current File.
     *
     * @param int $courseid Moodle course ID.
     * @param int $cmid Moodle course module ID.
     * @param int $fileid Selected Moodle stored file ID.
     * @return stored_file
     */
    private static function file_for_module(int $courseid, int $cmid, int $fileid): stored_file {
        $cm = get_fast_modinfo($courseid)->get_cms()[$cmid] ?? null;
        [$files] = self::inspect_module($cm);
        $file = $files[$fileid] ?? null;
        if (!$file || !self::actor_can_ingest($cm)) {
            throw new moodle_exception('sourceunavailable', 'local_rayeshcore');
        }
        return $file;
    }

    /**
     * Resolve the primary local file and attached PDFs only when all native ancestors are open.
     *
     * @param cm_info|null $cm Moodle File course module.
     * @return array{0: array<int, stored_file>, 1: ?string}
     */
    private static function inspect_module(?cm_info $cm): array {
        global $DB;

        if (!$cm || $cm->modname !== 'resource' || $cm->deletioninprogress) {
            return [[], source_lifecycle::DELETED];
        }
        if (!$cm->visible || !$cm->visibleoncoursepage || !$DB->get_field('course', 'visible', ['id' => $cm->course])
                || !course_visibility::unrestricted($cm->availability)
                || !course_visibility::section_is_open($cm->get_section_info())) {
            return [[], source_lifecycle::RESTRICTED];
        }
        $files = get_file_storage()->get_area_files($cm->context->id, 'mod_resource', 'content', 0, 'sortorder DESC, id ASC', false);
        $primary = reset($files);
        if (!$primary) {
            return [[], source_lifecycle::DELETED];
        }
        $eligible = [];
        foreach ($files as $file) {
            if (!$file->is_external_file() && ($file === $primary || self::is_pdf($file))) {
                $eligible[$file->get_id()] = $file;
            }
        }
        return [$eligible, $eligible ? null : source_lifecycle::REPLACED];
    }

    /** Identify PDF attachments eligible for preparation. */
    public static function is_pdf(stored_file $file): bool {
        return strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION)) === 'pdf';
    }

    /**
     * Preserve the actor's current access checks independently of global Source eligibility.
     *
     * @param cm_info $cm Moodle File course module
     * @return bool
     */
    private static function actor_can_ingest(cm_info $cm): bool {
        return $cm->uservisible && has_capability('mod/resource:view', $cm->context)
            && has_capability('local/rayeshcore:ingestsource', $cm->context);
    }

    /**
     * Whether this actor can identify the current native resource in source history.
     *
     * @internal For course-scoped Source Lifecycle metadata.
     * @param int $courseid current course
     * @param int $cmid Moodle File activity ID
     * @return bool
     */
    public static function can_identify(int $courseid, int $cmid): bool {
        $cm = get_fast_modinfo($courseid)->get_cms()[$cmid] ?? null;
        return $cm && $cm->modname === 'resource' && self::actor_can_ingest($cm);
    }

    /**
     * Report a withdrawn revision without disclosing any stored source content.
     *
     * @param string $reason persisted withdrawal reason
     */
    private static function throw_withdrawal(string $reason): never {
        throw new moodle_exception($reason === source_lifecycle::REPLACED ? 'sourcechanged' : 'sourcewithdrawn', 'local_rayeshcore');
    }

    /**
     * Hashes the local File without buffering its contents.
     *
     * @param stored_file $file Local Moodle File.
     * @return string SHA-256 fingerprint.
     */
    private static function fingerprint(stored_file $file): string {
        $handle = $file->get_content_file_handle();
        if (!is_resource($handle)) {
            throw new moodle_exception('sourceunavailable', 'local_rayeshcore');
        }
        try {
            $hash = hash_init('sha256');
            if (hash_update_stream($hash, $handle) !== (int) $file->get_filesize()) {
                throw new moodle_exception('sourceunavailable', 'local_rayeshcore');
            }
            return hash_final($hash);
        } finally {
            fclose($handle);
        }
    }
}
