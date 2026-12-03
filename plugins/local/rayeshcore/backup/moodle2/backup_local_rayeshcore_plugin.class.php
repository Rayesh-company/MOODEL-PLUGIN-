<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

defined('MOODLE_INTERNAL') || die();

/** Adds minimized Rayesh mappings to the native course backup. */
class backup_local_rayeshcore_plugin extends backup_local_plugin {
    /** Mark native transcript Files even in an individual activity backup. */
    protected function define_module_plugin_structure(): void {
        $cmid = $this->task->get_moduleid();
        $descriptor = \local_rayeshcore\restore_links::backup_transcript($cmid);
        $restrictsource = \local_rayeshcore\restore_links::backup_restricted_source($cmid);
        if (!$descriptor && !$restrictsource) {
            return;
        }
        $tree = new backup_nested_element($this->get_recommended_name());
        $this->get_plugin_element()->add_child($tree);
        if ($descriptor) {
            $file = new backup_nested_element('transcript', null, ['fingerprint']);
            $tree->add_child($file);
            $file->set_source_array([$descriptor]);
        }
        if ($restrictsource) {
            $source = new backup_nested_element('restrictedsource', null, ['restricted']);
            $tree->add_child($source);
            $source->set_source_array([['restricted' => 1]]);
        }
    }

    /** Defines course-level descriptors, including when a native activity is omitted from the backup. */
    protected function define_course_plugin_structure(): void {
        $plugin = $this->get_plugin_element();
        $tree = new backup_nested_element($this->get_recommended_name());
        $plugin->add_child($tree);

        $sources = new backup_nested_element('sources');
        $source = new backup_nested_element('source', ['id'], ['cmid', 'pathhash', 'nativehash', 'fingerprint', 'withdrawn']);
        $tree->add_child($sources);
        $sources->add_child($source);
        $source->set_source_array(\local_rayeshcore\restore_links::backup_sources($this->task->get_courseid()));

        $publications = new backup_nested_element('publications');
        $publications->add_child($publication = new backup_nested_element('publication', ['id'], ['cmid']));
        $tree->add_child($publications);
        $publication->set_source_array(\local_rayeshcore\restore_links::backup_publications($this->task->get_courseid()));
    }
}
