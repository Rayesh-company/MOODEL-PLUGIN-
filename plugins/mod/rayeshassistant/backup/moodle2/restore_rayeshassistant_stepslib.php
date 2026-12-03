<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

defined('MOODLE_INTERNAL') || die();

/** Creates a fresh activity and maps only destination File candidates. */
class restore_rayeshassistant_activity_structure_step extends restore_activity_structure_step {
    /** @var int fresh Assistant instance */
    private int $instanceid;
    /** @var int[] old native File module IDs, zero when already unresolved */
    private array $references = [];

    protected function define_structure(): array {
        return $this->prepare_activity_structure([
            new restore_path_element('rayeshassistant', '/activity/rayeshassistant'),
            new restore_path_element('rayeshassistant_source', '/activity/rayeshassistant/sources/source'),
        ]);
    }

    /** Preserve supported settings and always require current assessment protection. */
    protected function process_rayeshassistant(array $data): void {
        global $DB;

        $now = time();
        $mode = $data['mode'] ?? 'explain';
        $retention = (int) ($data['retentiondays'] ?? 0);
        $this->instanceid = $DB->insert_record('rayeshassistant', (object) [
            'course' => $this->get_courseid(), 'name' => $data['name'], 'intro' => $data['intro'] ?? '',
            'introformat' => (int) ($data['introformat'] ?? FORMAT_PLAIN),
            'mode' => in_array($mode, \mod_rayeshassistant\activity::modes(), true) ? $mode : 'explain',
            'retentiondays' => in_array($retention, \mod_rayeshassistant\activity::retention_options(), true) ? $retention : 0,
            'restrictactivequiz' => 1, 'timecreated' => $now, 'timemodified' => $now,
        ]);
        $this->apply_activity_instance($this->instanceid);
    }

    /** Store archive references only until Moodle finishes building its mapping table. */
    protected function process_rayeshassistant_source(array $data): void {
        if (count($this->references) < \mod_rayeshassistant\activity::MAX_PUBLICATIONS) {
            $this->references[] = filter_var($data['sourcecmid'] ?? null, FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]) ?: 0;
        }
    }

    protected function after_execute(): void {
        $this->add_related_files('mod_rayeshassistant', 'intro', null);
    }

    protected function after_restore(): void {
        $references = array_map(fn(int $cmid): int => $cmid ? (int) $this->get_mappingid('course_module', $cmid) : 0,
            $this->references);
        \mod_rayeshassistant\restore_scope::record_candidates($this->get_courseid(), $this->instanceid, $references);
    }
}
