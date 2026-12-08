<?php
namespace local_rayeshcore;

/** Teacher-only preparation of registered native sources. */
final class source_preparation {
    public static function is_video(\stored_file $file): bool {
        return str_starts_with($file->get_mimetype(), 'video/')
            || in_array(strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION)),
                ['mp4', 'webm', 'mkv', 'mov'], true);
    }
    public static function is_media(string $mime, string $filename): bool {
        return str_starts_with($mime, 'video/') || str_starts_with($mime, 'audio/')
            || in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), ['mp4', 'm4a', 'mp3', 'wav', 'ogg', 'webm', 'mkv', 'mov'], true);
    }

    public static function directory(int $courseid, int $sourceid): string {
        return make_temp_directory("rayesh-avalai-preparation/$courseid-$sourceid");
    }

    public static function is_document(string $mime, string $filename): bool {
        return self::uses_ocr($filename) || str_starts_with($mime, 'text/') || in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)),
            ['pdf', 'doc', 'docx', 'docm', 'dotx', 'ppt', 'pptx', 'pptm', 'potx', 'odt', 'odp', 'rtf',
                'html', 'htm', 'txt', 'md', 'markdown', 'csv', 'tsv', 'json', 'xml'], true);
    }

    public static function uses_ocr(string $filename): bool {
        return in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), ['pdf', 'jpg', 'jpeg', 'png', 'tif', 'tiff'], true);
    }

    public static function quiz_text(int $courseid, \stored_file $file): string {
        if (!has_capability('local/rayeshcore:usestudio', \context_course::instance($courseid))) {
            return '';
        }
        foreach (source_registry::list_resources($courseid) as $resource) {
            if ($resource['fileid'] === (int) $file->get_id() && $resource['revisionid']) {
                source_registry::resolve($courseid, $resource['revisionid']);
                $result = self::result($courseid, $resource['revisionid']);
                $text = implode("\n", array_column($result['segments'] ?? $result['pages'] ?? [], 'text'));
                return $text;
            }
        }
        return '';
    }

    public static function result(int $courseid, int $sourceid): ?array {
        global $DB;
        $path = self::directory($courseid, $sourceid) . '/result.json';
        if (!is_file($path)) {
            return null;
        }
        $result = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $request = json_decode(file_get_contents(dirname($path) . '/request.json'), true, flags: JSON_THROW_ON_ERROR);
        $file = source_registry::resolve($courseid, $sourceid);
        $fingerprint = $DB->get_field('local_rayeshcore_source_revs', 'fingerprint',
            ['id' => $sourceid, 'courseid' => $courseid], MUST_EXIST);
        if (!is_array($result) || ($request['fingerprint'] ?? null) !== $fingerprint
                || ($request['contenthash'] ?? null) !== $file->get_contenthash()) {
            throw new \moodle_exception('sourcechanged', 'local_rayeshcore');
        }
        // Existing results inherit the checked original request identity. New results must carry it explicitly.
        if (isset($result['version'])) {
            $expected = ['version' => 1, 'courseid' => $courseid, 'sourceid' => $sourceid,
                'fingerprint' => $fingerprint, 'contenthash' => $file->get_contenthash(), 'kind' => $request['kind']];
            foreach ($expected as $key => $value) {
                if (($result[$key] ?? null) !== $value) {
                    throw new \moodle_exception('sourcechanged', 'local_rayeshcore');
                }
            }
            if (!empty($request['visualExtraction']) && empty($result['visualExtraction'])) {
                throw new \moodle_exception('processinginvalid', 'local_rayeshcore');
            }
        } else if (isset($request['version'])) {
            throw new \moodle_exception('processinginvalid', 'local_rayeshcore');
        }
        return $result;
    }

    public static function queue(int $courseid, int $sourceid, \stored_file $file, bool $visuals = false): void {
        global $DB;
        $directory = self::directory($courseid, $sourceid);
        $lock = \core\lock\lock_config::get_lock_factory('local_rayeshcore_sources')->get_lock("prepare:$sourceid", 5);
        if (!$lock) {
            throw new \moodle_exception('sourcebusy', 'local_rayeshcore');
        }
        try {
            $upgradevisuals = $visuals && self::is_video($file) && is_file("$directory/result.json");
            if (!is_file("$directory/request.json") || $upgradevisuals) {
                $fingerprint = $DB->get_field('local_rayeshcore_source_revs', 'fingerprint',
                    ['id' => $sourceid, 'courseid' => $courseid], MUST_EXIST);
                $request = ['version' => 1, 'courseid' => $courseid, 'sourceid' => $sourceid,
                    'fingerprint' => $fingerprint, 'contenthash' => $file->get_contenthash(),
                    'kind' => self::uses_ocr($file->get_filename()) ? 'pdf' : 'media'];
                if (self::is_video($file)) {
                    $request['visualExtraction'] = true;
                }
                if (!file_put_contents("$directory/request.tmp", json_encode($request, JSON_THROW_ON_ERROR))
                        || !rename("$directory/request.tmp", "$directory/request.json")) {
                    throw new \moodle_exception('processingunavailable', 'local_rayeshcore');
                }
                if ($upgradevisuals && !rename("$directory/result.json", "$directory/result-before-visuals-" . time() . '.json')) {
                    throw new \moodle_exception('processingunavailable', 'local_rayeshcore');
                }
            }
            if (is_file("$directory/error.json")) {
                unlink("$directory/error.json");
            }
        } finally {
            $lock->release();
        }
    }
}
