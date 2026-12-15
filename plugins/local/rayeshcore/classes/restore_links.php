<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use context_module;
use core\event\course_deleted;
use moodle_exception;
use stdClass;
use stored_file;

/** Restores isolated course mappings without carrying draft data or release authority. */
final class restore_links {
    private const TABLE = 'local_rayeshcore_restore_links';

    /** Mark previously published, staged, or restored transcript Files in native activity backups. */
    public static function backup_transcript(int $cmid): ?array {
        global $DB;

        $cm = get_coursemodule_from_id('resource', $cmid);
        if (!$cm) {
            return null;
        }
        $native = $DB->get_records('local_rayeshcore_publications', [
            'nativecmid' => $cmid, 'nativeinstanceid' => $cm->instance, 'component' => 'mod_resource',
        ], 'id DESC', 'id, status, nativehash', 0, 1);
        $receipt = reset($native);
        $context = context_module::instance($cmid);
        if ($receipt) {
            $intro = $DB->get_field('resource', 'intro', ['id' => $cm->instance, 'course' => $cm->course], MUST_EXIST);
            $fingerprint = $receipt->status === 'published' && $receipt->nativehash
                ? transcript_publication::portable_fingerprint($context->id, $intro, $receipt->nativehash) : null;
            return ['fingerprint' => $fingerprint ?? ''];
        }
        $previous = $DB->get_records(self::TABLE, ['courseid' => $cm->course, 'kind' => 'transcript', 'cmid' => $cmid,
            'instanceid' => $cm->instance], 'id DESC', 'id, fingerprint', 0, 1);
        $restored = reset($previous);
        if (!$restored) {
            return null;
        }
        $fingerprint = transcript_publication::portable_fingerprint($context->id, expected: $restored->fingerprint);
        return ['fingerprint' => $fingerprint === $restored->fingerprint ? ($fingerprint ?? '') : ''];
    }

    /** Identify registered native Files whose visibility or availability may broaden in the copy. */
    public static function backup_restricted_source(int $cmid): bool {
        global $DB;

        $cm = get_coursemodule_from_id('resource', $cmid);
        if (!$cm) {
            return false;
        }
        $section = $DB->get_record('course_sections', ['id' => $cm->section, 'course' => $cm->course], 'visible, availability');
        if ($cm->visible && empty($cm->availability) && empty($cm->groupingid)
                && $section && $section->visible && empty($section->availability)) {
            return false;
        }
        $key = ['courseid' => $cm->course, 'cmid' => $cmid];
        return $DB->record_exists('local_rayeshcore_source_revs', $key) || $DB->record_exists(self::TABLE, $key + ['kind' => 'source']);
    }

    /** Keep an imported Rayesh File private even when native group restrictions are omitted. */
    public static function hide_restored_file(int $courseid, int $cmid): void {
        global $DB;

        $resourceid = $DB->get_field('modules', 'id', ['name' => 'resource'], MUST_EXIST);
        $DB->set_field('course_modules', 'visible', 0, ['id' => $cmid, 'course' => $courseid, 'module' => $resourceid]);
        $DB->set_field('course_modules', 'visibleold', 0, ['id' => $cmid, 'course' => $courseid, 'module' => $resourceid]);
    }

    /** Recognize the old Rayesh File format without treating archived text as approved. */
    public static function is_legacy_transcript(int $courseid, int $cmid, int $oldcontextid): bool {
        global $DB;

        $cm = get_coursemodule_from_id('resource', $cmid, $courseid);
        if (!$cm) {
            return false;
        }
        $intro = $DB->get_field('resource', 'intro', ['id' => $cm->instance, 'course' => $courseid], MUST_EXIST);
        $contextid = context_module::instance($cmid)->id;
        preg_match_all('~<a\b[^>]*?\bhref\s*=\s*(["\'])(.*?)\1~is', (string) $intro, $matches);
        foreach ($matches[2] as $link) {
            $url = parse_url(html_entity_decode($link, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $path = $url['path'] ?? '';
            if (str_ends_with($path, '/pluginfile.php')) {
                parse_str($url['query'] ?? '', $query);
                $path .= is_string($query['file'] ?? null) ? $query['file'] : '';
            }
            if (preg_match('~/pluginfile\.php/([1-9][0-9]*)/mod_resource/content/[1-9][0-9]*/captions\.vtt\z~',
                    $path, $caption) && in_array((int) $caption[1], [$contextid, $oldcontextid], true)) {
                return true;
            }
        }
        return transcript_publication::portable_fingerprint($contextid) !== null;
    }

    /** Record a course-local transcript mapping without recovering any original authority. */
    public static function stage_transcript(int $courseid, int $cmid, string $restoreid, ?string $expected): void {
        global $DB;

        $cm = get_coursemodule_from_id('resource', $cmid, $courseid);
        if (!$cm || $cm->deletioninprogress) {
            return;
        }
        self::hide_restored_file($courseid, $cmid);
        $context = context_module::instance($cmid);
        $resource = $DB->get_record('resource', ['id' => $cm->instance, 'course' => $courseid], 'revision', MUST_EXIST);
        $fingerprint = transcript_publication::portable_fingerprint($context->id, expected: $expected);
        $verified = $fingerprint !== null && $expected !== null && hash_equals($expected, $fingerprint);
        $key = hash('sha256', "$restoreid:$courseid:transcript:$cmid");
        $transaction = $DB->start_delegated_transaction();
        // Discard the original context URL even when the file fingerprint does not match.
        $intro = $verified && transcript_publication::has_legacy_caption_pair($context->id)
            ? transcript_publication::caption_intro($context->id, $resource->revision) : '';
        $DB->update_record('resource', (object) [
            'id' => $cm->instance, 'intro' => $intro,
            'introformat' => FORMAT_HTML,
        ]);
        if (!$DB->record_exists(self::TABLE, ['linkkey' => $key])) {
            $DB->insert_record(self::TABLE, (object) [
                'courseid' => $courseid, 'kind' => 'transcript', 'status' => $verified ? 'pending' : 'unresolved',
                'cmid' => $cmid, 'instanceid' => $cm->instance, 'fingerprint' => $verified ? $fingerprint : null,
                'linkkey' => $key, 'timecreated' => time(),
            ]);
        }
        $transaction->allow_commit();
        \course_modinfo::clear_instance_cache($courseid);
    }

    /**
     * Exports minimal source descriptors for the native backup plan.
     *
     * @internal For Moodle course backup only.
     * @param int $courseid native course ID
     * @return array de-identified source descriptors
     */
    public static function backup_sources(int $courseid): array {
        global $DB;

        $sources = [];
        $mapped = [];
        $add = static function (stdClass $row, bool $withdrawn) use (&$sources, &$mapped): void {
            $key = json_encode([$row->cmid, $row->pathhash, $row->fingerprint], JSON_THROW_ON_ERROR);
            $index = $row->cmid === null ? count($sources) : ($mapped[$key] ??= count($sources));
            if ($withdrawn || !isset($sources[$index])) {
                $sources[$index] = ['id' => $index + 1, 'cmid' => $row->cmid, 'pathhash' => $row->pathhash,
                    'nativehash' => $row->nativehash, 'fingerprint' => $row->fingerprint, 'withdrawn' => (int) $withdrawn];
            }
        };
        $active = $DB->get_recordset('local_rayeshcore_source_revs', ['courseid' => $courseid], 'id',
            'id, cmid, filepath, filename, nativehash, fingerprint, timewithdrawn');
        try {
            foreach ($active as $row) {
                $row->pathhash = self::path_hash($row->filepath, $row->filename);
                $add($row, $row->timewithdrawn !== null);
            }
        } finally {
            $active->close();
        }
        $restored = $DB->get_recordset(self::TABLE, ['courseid' => $courseid, 'kind' => 'source'], 'id',
            'id, cmid, pathhash, nativehash, fingerprint, status');
        try {
            foreach ($restored as $row) {
                $add($row, $row->status === 'withdrawn');
            }
        } finally {
            $restored->close();
        }
        return $sources;
    }

    /**
     * Exports native Quiz pointers without approval, receipt, author or question data.
     *
     * @internal For Moodle course backup only.
     * @param int $courseid native course ID
     * @return array native module mappings
     */
    public static function backup_publications(int $courseid): array {
        global $DB;

        $existing = $DB->get_fieldset_sql(
            "SELECT pub.nativecmid
               FROM {local_rayeshcore_publications} pub
               JOIN {local_rayeshcore_artifact_revs} r ON r.id = pub.revisionid
               JOIN {local_rayeshcore_artifacts} a ON a.id = r.artifactid
               JOIN {local_rayeshcore_packages} p ON p.id = a.packageid
              WHERE p.courseid = :courseid AND pub.component = :component AND pub.status IN (:active, :legacy)
           ORDER BY pub.id",
            ['courseid' => $courseid, 'component' => 'mod_quiz', 'active' => 'published',
                'legacy' => artifact_registry::LEGACY_PROVENANCE],
        );
        $restored = $DB->get_fieldset_select(self::TABLE, 'cmid', 'courseid = ? AND kind = ?', [$courseid, 'publication']);
        $descriptors = [];
        $mapped = [];
        foreach (array_merge($existing, $restored) as $cmid) {
            if ($cmid !== null) {
                if (isset($mapped[$cmid])) {
                    continue;
                }
                $mapped[$cmid] = true;
            }
            $descriptors[] = ['id' => count($descriptors) + 1, 'cmid' => $cmid];
        }
        return $descriptors;
    }

    /**
     * Records descriptors from Moodle's final restore step; no content is copied or dispatched here.
     *
     * @internal For the native restore task only.
     * @param int $courseid destination Moodle course ID
     * @param string $restoreid native restore run identity
     * @param array $descriptors mappings already translated via Moodle's restore table
     */
    public static function stage(int $courseid, string $restoreid, array $descriptors): void {
        global $DB;

        if (!$descriptors) {
            return;
        }
        $transaction = $DB->start_delegated_transaction();
        foreach ($descriptors as $entry) {
            $data = $entry['data'];
            $kind = $entry['kind'];
            $oldid = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$oldid) {
                continue;
            }
            $key = hash('sha256', "$restoreid:$courseid:$kind:$oldid");
            if ($DB->record_exists(self::TABLE, ['linkkey' => $key])) {
                continue;
            }
            $cmid = $data['cmid'] ?? null;
            $record = (object) [
                'courseid' => $courseid, 'kind' => $kind, 'status' => 'unresolved', 'linkkey' => $key, 'timecreated' => time(),
            ];
            if ($kind === 'publication') {
                $cm = $cmid ? get_coursemodule_from_id('quiz', $cmid, $courseid) : null;
                if ($cm && !$cm->deletioninprogress && $DB->record_exists('quiz', ['id' => $cm->instance, 'course' => $courseid])) {
                    $record->cmid = $cm->id;
                    $record->instanceid = $cm->instance;
                    $record->status = 'mapped';
                }
            } else if ($kind === 'source') {
                foreach (['pathhash' => 64, 'nativehash' => 40, 'fingerprint' => 64] as $field => $length) {
                    $value = $data[$field] ?? null;
                    if (!is_string($value) || !preg_match('/\A[0-9a-f]{' . $length . '}\z/', $value)) {
                        continue 2;
                    }
                    $record->{$field} = $value;
                }
                $cm = $cmid ? get_coursemodule_from_id('resource', $cmid, $courseid) : null;
                if ($cm && !$cm->deletioninprogress) {
                    $record->cmid = $cm->id;
                    $record->instanceid = $cm->instance;
                    if (self::matches_source($record)) {
                        $record->status = 'pending';
                    }
                }
                if ((string) ($data['withdrawn'] ?? '0') === '1') {
                    $record->status = 'withdrawn';
                }
            } else {
                continue;
            }
            $DB->insert_record(self::TABLE, $record);
        }
        $transaction->allow_commit();
    }

    /**
     * Removes minimized restore metadata when Moodle deletes the destination course.
     *
     * @param course_deleted $event Moodle course deletion event
     */
    public static function course_deleted(course_deleted $event): void {
        global $DB;

        $DB->delete_records(self::TABLE, ['courseid' => $event->objectid]);
    }

    /**
     * Returns only metadata the current destination-course actor can see.
     *
     * @param int $courseid native course ID
     * @return stdClass[] course-scoped restore mappings
     */
    public static function list_for_course(int $courseid): array {
        global $DB;

        $context = studio_access::require_course($courseid);
        $caningest = has_capability('local/rayeshcore:ingestsource', $context);
        $modules = get_fast_modinfo($courseid)->get_cms();
        $records = [];
        foreach ($DB->get_records(self::TABLE, ['courseid' => $courseid], 'id DESC') as $row) {
            $cm = $modules[(int) $row->cmid] ?? null;
            if ($row->kind === 'publication' && $row->status === 'mapped' && (!$cm || $cm->modname !== 'quiz'
                    || (int) $cm->instance !== (int) $row->instanceid || !$cm->uservisible || $cm->deletioninprogress
                    || !has_capability('mod/quiz:view', $cm->context))) {
                continue;
            }
            if ($row->kind === 'source' && ($row->cmid ? !source_registry::can_identify($courseid, $row->cmid) : !$caningest)) {
                continue;
            }
            if ($row->kind === 'transcript' && (!$cm || $cm->modname !== 'resource'
                    || (int) $cm->instance !== (int) $row->instanceid || !$cm->uservisible || $cm->deletioninprogress
                    || !has_capability('mod/resource:view', $cm->context))) {
                continue;
            }
            $records[$row->id] = $row;
        }
        return $records;
    }

    /**
     * Creates a new actor-authorized Source Revision for an exact mapped destination File.
     *
     * @param int $courseid native course ID
     * @param int $mappingid restore descriptor ID
     * @return stdClass newly registered or existing destination Source Revision
     */
    public static function register_source(int $courseid, int $mappingid): stdClass {
        global $DB;

        studio_access::require_course($courseid);
        $mapping = $DB->get_record(self::TABLE, ['id' => $mappingid, 'courseid' => $courseid, 'kind' => 'source']);
        if (!$mapping || !in_array($mapping->status, ['pending', 'registered', 'unresolved'], true) || !$mapping->cmid
                || !source_registry::can_identify($courseid, $mapping->cmid)) {
            throw new moodle_exception('sourceunavailable', 'local_rayeshcore');
        }
        $file = self::matches_source($mapping);
        if (!$file) {
            throw new moodle_exception('sourcechanged', 'local_rayeshcore');
        }
        $revision = source_registry::register($courseid, $mapping->cmid, $file->get_id(), $mapping->fingerprint);
        $DB->update_record(self::TABLE, (object) ['id' => $mapping->id, 'sourceid' => $revision->id, 'status' => 'registered']);
        return $revision;
    }

    /**
     * Prevents ordinary destination registration of the exact File carrying a withdrawal.
     *
     * @internal For the source registry.
     * @param int $courseid native course ID
     * @param int $cmid native File module ID
     * @param stored_file $file destination File
     * @param string $fingerprint current destination File SHA-256
     */
    public static function require_source_available(int $courseid, int $cmid, stored_file $file, string $fingerprint): void {
        global $DB;

        if ($DB->record_exists(self::TABLE, [
            'courseid' => $courseid, 'kind' => 'source', 'cmid' => $cmid, 'status' => 'withdrawn', 'fingerprint' => $fingerprint,
            'pathhash' => self::path_hash($file->get_filepath(), $file->get_filename()),
        ])) {
            throw new moodle_exception('sourcewithdrawn', 'local_rayeshcore');
        }
    }

    /**
     * Finds the destination resource file with the archived path and native content hash.
     *
     * @param stdClass $mapping course-scoped source descriptor
     * @return stored_file|null matching local Moodle File
     */
    private static function matches_source(stdClass $mapping): ?stored_file {
        $cm = get_coursemodule_from_id('resource', $mapping->cmid, $mapping->courseid);
        if (!$cm || $cm->deletioninprogress || (int) $cm->instance !== (int) $mapping->instanceid) {
            return null;
        }
        $context = context_module::instance($cm->id, IGNORE_MISSING);
        if (!$context) {
            return null;
        }
        $files = get_file_storage()->get_area_files($context->id, 'mod_resource', 'content', 0, 'sortorder DESC, id ASC', false);
        $primary = reset($files);
        foreach ($files as $file) {
            if (!$file->is_external_file() && ($file === $primary || source_registry::is_pdf($file))
                    && hash_equals($mapping->nativehash, $file->get_contenthash())
                    && hash_equals($mapping->pathhash, self::path_hash($file->get_filepath(), $file->get_filename()))) {
                return $file;
            }
        }
        return null;
    }

    /**
     * Preserves exact File identity without exporting the path or name.
     *
     * @param string $path local Moodle File API path
     * @param string $name file name
     * @return string logical identity used in the backup
     */
    private static function path_hash(string $path, string $name): string {
        return hash('sha256', json_encode([$path, $name], JSON_THROW_ON_ERROR));
    }
}
