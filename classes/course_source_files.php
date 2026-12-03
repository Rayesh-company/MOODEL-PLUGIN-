<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_aiquizgen;

use cm_info;
use context;
use Generator;
use moodle_exception;
use stored_file;

/**
 * Resolves the Moodle files available to the legacy quiz source selector.
 */
final class course_source_files {
    /** @var string[] Supported course module types. */
    private const MODNAMES = ['resource', 'folder'];

    /**
     * List selectable files and the activity that owns each file.
     *
     * @param int $courseid Course already validated by the external function.
     * @return Generator<array{cm_info, stored_file}>
     */
    public static function list(int $courseid): Generator {
        $modinfo = get_fast_modinfo($courseid);
        $storage = get_file_storage();
        foreach (self::MODNAMES as $modname) {
            foreach ($modinfo->get_instances_of($modname) as $cm) {
                if (!self::can_view($cm)) {
                    continue;
                }
                $files = $storage->get_area_files(
                    $cm->context->id,
                    'mod_' . $cm->modname,
                    'content',
                    0,
                    'sortorder DESC, id ASC',
                    false,
                );
                foreach ($files as $file) {
                    if (self::is_local_content($file, $cm)) {
                        yield [$cm, $file];
                    }
                }
            }
        }
    }

    /**
     * Revalidate every selected file before handing any file to extraction.
     *
     * @param int $courseid Course already validated by the external function.
     * @param int[] $fileids Stored file selection from the browser.
     * @return stored_file[]
     */
    public static function resolve(int $courseid, array $fileids): array {
        if ($fileids === []) {
            return [];
        }
        $modules = get_fast_modinfo($courseid)->get_cms();
        $storage = get_file_storage();
        $files = [];
        foreach (array_unique($fileids) as $fileid) {
            $file = $storage->get_file_by_id($fileid);
            $filecontext = $file ? context::instance_by_id($file->get_contextid(), IGNORE_MISSING) : false;
            $cm = $filecontext && $filecontext->contextlevel === CONTEXT_MODULE
                ? ($modules[$filecontext->instanceid] ?? null)
                : null;
            if (!$cm || !self::can_view($cm) || !self::is_local_content($file, $cm)) {
                throw new moodle_exception('source_unavailable', 'local_aiquizgen');
            }
            $files[] = $file;
        }
        return $files;
    }

    /**
     * Check the current actor's native course module access.
     *
     * @param cm_info $cm Moodle course module.
     * @return bool
     */
    private static function can_view(cm_info $cm): bool {
        return in_array($cm->modname, self::MODNAMES, true)
            && !$cm->deletioninprogress
            && $cm->uservisible
            && has_capability('mod/' . $cm->modname . ':view', $cm->context);
    }

    /**
     * Check the file against the activity's native content area.
     *
     * @param stored_file $file Moodle stored file.
     * @param cm_info $cm Owning course module.
     * @return bool
     */
    private static function is_local_content(stored_file $file, cm_info $cm): bool {
        return (int) $file->get_contextid() === $cm->context->id
            && $file->get_component() === 'mod_' . $cm->modname
            && $file->get_filearea() === 'content'
            && (int) $file->get_itemid() === 0
            && (int) $file->get_status() === 0
            && !$file->is_directory()
            && !$file->is_external_file();
    }
}
