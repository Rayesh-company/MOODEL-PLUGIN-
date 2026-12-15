<?php
// This file is part of Moodle - http://moodle.org/
// GNU General Public License, version 3 or later.

namespace local_aiquizgen;

defined('MOODLE_INTERNAL') || die();

/** Course-scoped, current-user-authorised source access. Never scan a student's submissions. */
final class learning_sources {
    public const TABLE = 'local_aiquizgen_lecture';
    public const MAXTEXT = 250000;
    private const MEDIA = ['mp3', 'wav', 'm4a', 'aac', 'flac', 'ogg', 'opus', 'mp4', 'webm', 'mov', 'mkv', 'avi', 'mpeg'];
    private const DOCUMENTS = ['pdf', 'docx', 'pptx', 'odt', 'odp', 'txt', 'md'];

    public static function cm(int $courseid, int $cmid, int $userid): ?\cm_info {
        $cms = get_fast_modinfo($courseid, $userid)->get_cms();
        $cm = $cms[$cmid] ?? null;
        if (!$cm || !$cm->uservisible || $cm->deletioninprogress ||
                !in_array($cm->modname, ['resource', 'folder', 'page'], true)) {
            return null;
        }
        return has_capability('mod/' . $cm->modname . ':view', \context_module::instance($cmid), $userid)
            ? $cm : null;
    }

    /** Validate the exact Moodle file area and live activity visibility, not just a supplied file ID. */
    public static function file(int $courseid, int $fileid, int $userid): ?\stored_file {
        $file = get_file_storage()->get_file_by_id($fileid);
        if (!$file || $file->is_directory() || $file->get_filearea() !== 'content' || $file->get_itemid() != 0) {
            return null;
        }
        $context = \context::instance_by_id($file->get_contextid(), IGNORE_MISSING);
        if (!$context || $context->contextlevel != CONTEXT_MODULE) {
            return null;
        }
        $cm = self::cm($courseid, (int)$context->instanceid, $userid);
        if (!$cm || !in_array($cm->modname, ['resource', 'folder'], true) ||
                $file->get_component() !== 'mod_' . $cm->modname) {
            return null;
        }
        return $file;
    }

    public static function supported(\stored_file $file, string $kind): bool {
        $ext = strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION));
        $size = $file->get_filesize();
        return $size > 0 && ($kind === 'media'
            ? in_array($ext, self::MEDIA, true) && $size <= 200 * 1024 * 1024
            : $kind === 'document' && in_array($ext, self::DOCUMENTS, true) && $size <= 10 * 1024 * 1024);
    }

    public static function options(int $courseid, int $userid, string $kind): array {
        $options = [];
        foreach (get_fast_modinfo($courseid, $userid)->get_cms() as $cm) {
            if (!in_array($cm->modname, ['resource', 'folder'], true) || !self::cm($courseid, $cm->id, $userid)) {
                continue;
            }
            $context = \context_module::instance($cm->id);
            $files = get_file_storage()->get_area_files($context->id, 'mod_' . $cm->modname,
                'content', 0, 'id ASC', false);
            foreach ($files as $file) {
                if (self::supported($file, $kind)) {
                    $options[$file->get_id()] = $cm->name . ' / ' . $file->get_filename();
                }
                if (count($options) >= 200) {
                    return $options;
                }
            }
        }
        return $options;
    }

    public static function live_file(\stdClass $row, int $userid): ?\stored_file {
        $file = self::file((int)$row->courseid, (int)$row->fileid, $userid);
        if (!$file || $file->get_contenthash() !== $row->contenthash ||
                \context::instance_by_id($file->get_contextid())->instanceid != $row->cmid) {
            return null;
        }
        return $file;
    }

    /** Published excerpts are re-authorised every request; stale and hidden files are excluded. */
    public static function sources(int $courseid, int $userid, bool $mediaonly = false): array {
        global $DB;
        $sources = [];
        $conditions = ['courseid' => $courseid, 'status' => 'published'];
        if ($mediaonly) {
            $conditions['kind'] = 'media';
        }
        foreach ($DB->get_records(self::TABLE, $conditions, 'id DESC', '*', 0, 100) as $row) {
            if ($row->kind === 'media' && !get_config('local_aiquizgen', 'enabletranscripts')) {
                continue;
            }
            $file = self::live_file($row, $userid);
            if ($file && trim((string)$row->body) !== '') {
                $cm = self::cm($courseid, $row->cmid, $userid);
                if ($cm) {
                    $sources['record:' . $row->id] = [
                        'name' => $cm->name . ' / ' . $file->get_filename(),
                        'cmid' => (int)$row->cmid, 'text' => (string)$row->body,
                        'url' => $cm->url->out(false),
                    ];
                }
            }
        }
        if (!$mediaonly) {
            foreach (get_fast_modinfo($courseid, $userid)->get_instances_of('page') as $cm) {
                if (!self::cm($courseid, $cm->id, $userid)) {
                    continue;
                }
                $page = $DB->get_record('page', ['id' => $cm->instance], 'id,content,contentformat');
                if (!$page) {
                    continue;
                }
                // Do not execute filters or embed external resources.
                $plain = $page->contentformat == FORMAT_HTML
                    ? html_entity_decode(strip_tags(preg_replace(
                        ['~<(script|style)\b[^>]*>.*?</\1>~is', '~</(?:p|div|li|h[1-6])>|<br\s*/?>~i'],
                        ['', "\n"], $page->content)), ENT_QUOTES | ENT_HTML5, 'UTF-8')
                    : $page->content;
                $plain = trim(mb_substr($plain, 0, self::MAXTEXT));
                if ($plain !== '') {
                    $sources['page:' . $cm->id] = [
                        'name' => $cm->name, 'cmid' => (int)$cm->id, 'text' => $plain,
                        'url' => $cm->url->out(false),
                    ];
                }
                if (count($sources) >= 100) {
                    break;
                }
            }
        }
        return $sources;
    }
}
