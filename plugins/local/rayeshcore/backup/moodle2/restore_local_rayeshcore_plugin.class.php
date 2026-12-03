<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

defined('MOODLE_INTERNAL') || die();

/** Collects and remaps course-level Rayesh descriptors after native Moodle restore. */
class restore_local_rayeshcore_plugin extends restore_local_plugin {
    /** @var array collected source and native Publication descriptors */
    private array $descriptors = [];
    /** @var array|null native transcript descriptor from this module's backup */
    private ?array $transcript = null;
    /** @var bool registered source File had native restrictions in the original course */
    private bool $restrictedsource = false;

    /** @return restore_path_element[] Native transcript copy safety metadata. */
    protected function define_module_plugin_structure(): array {
        return [
            new restore_path_element('rayesh_restore_transcript', $this->get_pathfor('/transcript')),
            new restore_path_element('rayesh_restore_restrictedsource', $this->get_pathfor('/restrictedsource')),
        ];
    }

    /** Accept the descriptor without copying approval or exposing its File. */
    public function process_rayesh_restore_transcript(array $data): void {
        $this->transcript = $data;
        \local_rayeshcore\restore_links::hide_restored_file($this->task->get_courseid(), $this->task->get_moduleid());
    }

    /** Preserve protection for an original registered File when native group mappings are incomplete. */
    public function process_rayesh_restore_restrictedsource(array $data): void {
        if ((string) ($data['restricted'] ?? '') === '1') {
            $this->restrictedsource = true;
            \local_rayeshcore\restore_links::hide_restored_file($this->task->get_courseid(), $this->task->get_moduleid());
        }
    }

    /** Remap the caption link only after the native Resource and files exist. */
    public function after_restore_module(): void {
        $courseid = $this->task->get_courseid();
        $cmid = $this->task->get_moduleid();
        if ($this->transcript !== null || \local_rayeshcore\restore_links::is_legacy_transcript($courseid, $cmid,
                (int) $this->task->get_old_contextid())) {
            \local_rayeshcore\restore_links::stage_transcript($courseid, $cmid,
                $this->get_restoreid(), $this->transcript['fingerprint'] ?? null);
        } else if ($this->restrictedsource) {
            \local_rayeshcore\restore_links::hide_restored_file($courseid, $cmid);
        }
    }

    /**
     * Defines the XML locations restored into a separate course.
     *
     * @return restore_path_element[]
     */
    protected function define_course_plugin_structure(): array {
        if ($this->task->get_target() !== backup::TARGET_NEW_COURSE) {
            return [];
        }
        return [
            new restore_path_element('rayesh_restore_source', $this->get_pathfor('/sources/source')),
            new restore_path_element('rayesh_restore_publication', $this->get_pathfor('/publications/publication')),
        ];
    }

    /** @param array $data source descriptor */
    public function process_rayesh_restore_source(array $data): void {
        $this->descriptors[] = ['kind' => 'source', 'data' => $data];
    }

    /** @param array $data native Publication descriptor */
    public function process_rayesh_restore_publication(array $data): void {
        $this->descriptors[] = ['kind' => 'publication', 'data' => $data];
    }

    /** Resolves the Moodle module mappings after the native activities and normal files are restored. */
    public function after_restore_course(): void {
        $descriptors = [];
        foreach ($this->descriptors as $entry) {
            $data = $entry['data'];
            $oldcmid = filter_var($data['cmid'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $data['cmid'] = $oldcmid ? ($this->get_mappingid('course_module', $oldcmid) ?: null) : null;
            $descriptors[] = ['kind' => $entry['kind'], 'data' => $data];
        }
        \local_rayeshcore\restore_links::stage($this->task->get_courseid(), $this->get_restoreid(), $descriptors);
    }
}
