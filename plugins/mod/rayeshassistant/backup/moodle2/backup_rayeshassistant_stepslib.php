<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

defined('MOODLE_INTERNAL') || die();

/** Writes only native configuration and source references, even when Moodle includes user data. */
class backup_rayeshassistant_activity_structure_step extends backup_activity_structure_step {
    protected function define_structure() {
        $assistant = new backup_nested_element('rayeshassistant', ['id'], ['name', 'intro', 'introformat', 'mode', 'retentiondays']);
        $sources = new backup_nested_element('sources');
        $source = new backup_nested_element('source', null, ['sourcecmid']);
        $assistant->add_child($sources);
        $sources->add_child($source);
        $assistant->set_source_table('rayeshassistant', ['id' => backup::VAR_ACTIVITYID]);
        $source->set_source_array(\mod_rayeshassistant\restore_scope::backup_references($this->task->get_activityid(),
            $this->task->get_courseid()));
        $assistant->annotate_files('mod_rayeshassistant', 'intro', null);
        return $this->prepare_activity_structure($assistant);
    }
}
