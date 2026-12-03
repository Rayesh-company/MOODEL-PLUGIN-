<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use core_availability\tree;
use core_course\section_info;
use core_courseformat\sectiondelegatemodule;

/** Evaluates native visibility independently of teachers' override permissions. */
final class course_visibility {
    /**
     * Check the selected section and all containing sections.
     *
     * @param section_info|null $section selected section
     * @return bool
     */
    public static function section_is_open(?section_info $section): bool {
        $seen = [];
        while ($section) {
            if (isset($seen[$section->id]) || !$section->visible || $section->is_orphan()
                    || !self::unrestricted($section->availability)) {
                return false;
            }
            if (!$section->is_delegated()) {
                return true;
            }
            $delegate = $section->get_component_instance();
            if (!$delegate instanceof sectiondelegatemodule || !$delegate->is_enabled()) {
                return false;
            }
            $module = $delegate->get_cm();
            if (!$module->visible || !$module->visibleoncoursepage || $module->deletioninprogress
                    || !self::unrestricted($module->availability)) {
                return false;
            }
            $seen[$section->id] = true;
            $section = $delegate->get_parent_section();
        }
        return false;
    }

    /**
     * Check that the native availability configuration adds no restrictions.
     *
     * @param string|null $conditions native availability tree serialized as JSON
     * @return bool
     */
    public static function unrestricted(?string $conditions): bool {
        if ($conditions === null || $conditions === '') {
            return true;
        }
        $structure = json_decode($conditions);
        if (($structure->c ?? null) !== []) {
            return false;
        }
        try {
            return (new tree($structure))->is_empty();
        } catch (\coding_exception $exception) {
            return false;
        }
    }
}
