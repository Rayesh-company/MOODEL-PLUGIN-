<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_aiquizgen;

/** Moodle-owned File and Folder references in a course workspace. */
final class moodle_plus_files {
    /** @var string Database table for attached Moodle revisions. */
    private const TABLE = 'local_aiquizgen_mpsource';

    /** @var int Maximum bytes returned by a plain-text preview. */
    private const PREVIEW_BYTES = 65536;

    /** @param \stdClass $course Authorized Moodle course */
    public function __construct(private readonly \stdClass $course) {
    }

    /** @return array Files the current teacher can use */
    public function catalog(): array {
        $files = [];
        $fs = get_file_storage();
        foreach (get_fast_modinfo($this->course)->get_cms() as $cm) {
            if (!$this->can_view($cm)) {
                continue;
            }
            $context = \context_module::instance($cm->id);
            foreach ($fs->get_area_files($context->id, 'mod_' . $cm->modname, 'content', 0, 'filepath, filename', false) as $file) {
                if (!$file->is_external_file()) {
                    $files[] = $this->describe($cm, $file);
                }
            }
        }
        return $files;
    }

    /** @return array Currently usable references for this notebook or course */
    public function references(string $notebook): array {
        global $DB;

        $conditions = ['courseid' => $this->course->id];
        if ($notebook !== '') {
            $conditions['notebookid'] = $notebook;
        }
        $files = [];
        foreach ($DB->get_records(self::TABLE, $conditions, 'id DESC') as $reference) {
            $resolved = $this->resolve($reference->cmid, $reference->storedfileid, $reference->contenthash);
            if ($resolved) {
                $files[] = $this->describe_reference($reference, ...$resolved);
            }
        }
        return $files;
    }

    /** Return the existing reference on a retry, or attach the currently authorized revision. */
    public function attach(string $notebook, int $cmid, int $fileid, string $revision): ?array {
        global $DB;

        $identity = [
            'courseid' => $this->course->id,
            'notebookid' => $notebook,
            'storedfileid' => $fileid,
            'contenthash' => $revision,
        ];
        $factory = \core\lock\lock_config::get_lock_factory('local_aiquizgen_mpsource');
        $lock = $factory->get_lock(hash('sha256', implode('|', $identity)), 5);
        if (!$lock) {
            throw new \core\exception\moodle_exception('locktimeout');
        }
        try {
            $resolved = $this->resolve($cmid, $fileid, $revision);
            if (!$resolved) {
                return null;
            }
            $reference = $DB->get_record(self::TABLE, $identity);
            if (!$reference) {
                $reference = (object) ($identity + ['cmid' => $cmid, 'timecreated' => time()]);
                $reference->id = $DB->insert_record(self::TABLE, $reference);
            }
            return $this->describe_reference($reference, ...$resolved);
        } finally {
            $lock->release();
        }
    }

    /** Return the resolved facts and the original file for a current source reference. */
    public function reference(int $id, string $notebook = ''): ?array {
        global $DB;

        $conditions = ['id' => $id, 'courseid' => $this->course->id];
        if ($notebook !== '') {
            $conditions['notebookid'] = $notebook;
        }
        $reference = $DB->get_record(self::TABLE, $conditions);
        if (!$reference) {
            return null;
        }
        $resolved = $this->resolve($reference->cmid, $reference->storedfileid, $reference->contenthash);
        if (!$resolved) {
            return null;
        }
        return ['metadata' => $this->describe_reference($reference, ...$resolved), 'file' => $resolved[1]];
    }

    /** Return the original stored file only if this reference is still current and accessible. */
    public function referenced_file(int $id): ?\stored_file {
        return $this->reference($id)['file'] ?? null;
    }

    /** Remove an available reference without changing its Moodle activity or file. */
    public function detach(int $id): bool {
        global $DB;

        if (!$this->referenced_file($id)) {
            return false;
        }
        $DB->delete_records(self::TABLE, ['id' => $id, 'courseid' => $this->course->id]);
        return true;
    }

    /** Read a bounded excerpt from a native plain-text file. */
    public static function text_preview(\stored_file $file): ?array {
        if ($file->get_mimetype() !== 'text/plain') {
            return null;
        }
        $handle = $file->get_content_file_handle();
        if (!is_resource($handle)) {
            return null;
        }
        try {
            $text = stream_get_contents($handle, self::PREVIEW_BYTES);
        } finally {
            fclose($handle);
        }
        if ($text === false) {
            return null;
        }
        return ['text' => $text, 'truncated' => $file->get_filesize() > self::PREVIEW_BYTES];
    }

    /** Match the native activity, file area and immutable content hash. */
    private function resolve(int $cmid, int $fileid, string $revision): ?array {
        $cm = get_fast_modinfo($this->course)->get_cms()[$cmid] ?? null;
        if (!$cm || !$this->can_view($cm)) {
            return null;
        }
        try {
            require_login($this->course, false, $cm, false, true);
        } catch (\core\exception\moodle_exception $exception) {
            return null;
        }
        $context = \context_module::instance($cm->id);
        $file = get_file_storage()->get_file_by_id($fileid);
        if (!$file || $file->get_contextid() != $context->id || $file->get_component() !== 'mod_' . $cm->modname
                || $file->get_filearea() !== 'content' || $file->get_itemid() != 0
                || $file->is_directory() || $file->is_external_file() || !hash_equals($file->get_contenthash(), $revision)) {
            return null;
        }
        return [$cm, $file];
    }

    /** Use the activity visibility and view capability enforced by resource and folder file serving. */
    private function can_view(\cm_info $cm, ?int $userid = null): bool {
        if ($cm->deletioninprogress || !$cm->uservisible || !in_array($cm->modname, ['resource', 'folder'], true)) {
            return false;
        }
        return has_capability("mod/{$cm->modname}:view", \context_module::instance($cm->id), $userid);
    }

    /** Recheck a validated file's native activity for another enrolled user without changing the Moodle session. */
    public function can_read_module(int $cmid, int $userid): bool {
        $cm = get_fast_modinfo($this->course, $userid)->get_cms()[$cmid] ?? null;
        return $cm && $this->can_view($cm, $userid);
    }

    /** Metadata for an available Moodle file, before it is attached. */
    private function describe(\cm_info $cm, \stored_file $file): array {
        return [
            'cmid' => (int) $cm->id,
            'activity' => $cm->name,
            'kind' => $cm->modname,
            'fileid' => (int) $file->get_id(),
            'filename' => $file->get_filename(),
            'path' => $file->get_filepath(),
            'bytes' => (int) $file->get_filesize(),
            'mimetype' => $file->get_mimetype(),
            'revision' => $file->get_contenthash(),
        ];
    }

    /** Metadata for a live reference. */
    private function describe_reference(\stdClass $reference, \cm_info $cm, \stored_file $file): array {
        return $this->describe($cm, $file) + ['id' => (int) $reference->id, 'notebook' => $reference->notebookid];
    }
}
