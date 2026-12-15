<?php
// This file is part of Moodle - http://moodle.org/
// GNU General Public License, version 3 or later.

namespace local_aiquizgen;

defined('MOODLE_INTERNAL') || die();

/** Execute only a trusted administrator-configured local binary, without a shell. */
final class learning_worker {
    public static function executable(): string {
        $configured = (string)get_config('local_aiquizgen', 'lectureworker');
        $path = $configured !== '' ? realpath($configured) : false;
        if (!$path || !is_file($path) || !is_executable($path) || !function_exists('proc_open')) {
            throw new \moodle_exception('workernotconfigured', 'local_aiquizgen');
        }
        return $path;
    }

    public static function run(array $args, int $timeout, int $maxbytes): string {
        $directory = make_request_directory();
        $out = $directory . '/lecture-out-' . bin2hex(random_bytes(8));
        $err = $out . '.err';
        $proc = proc_open(array_merge([self::executable()], $args), [
            0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w'],
        ], $pipes);
        if (!is_resource($proc)) {
            throw new \moodle_exception('workerfailed', 'local_aiquizgen');
        }
        fclose($pipes[0]);
        $deadline = microtime(true) + $timeout;
        $finished = false;
        try {
            do {
                $status = proc_get_status($proc);
                clearstatcache(true, $out);
                clearstatcache(true, $err);
                if ((is_file($out) && filesize($out) > $maxbytes) ||
                        (is_file($err) && filesize($err) > 1024 * 1024) ||
                        microtime(true) > $deadline) {
                    throw new \moodle_exception('workerfailed', 'local_aiquizgen');
                }
                if (!$status['running']) {
                    $finished = true;
                    if ($status['exitcode'] !== 0) {
                        throw new \moodle_exception('workerfailed', 'local_aiquizgen');
                    }
                    $result = file_get_contents($out, false, null, 0, $maxbytes + 1);
                    if ($result === false || strlen($result) > $maxbytes || !mb_check_encoding($result, 'UTF-8')) {
                        throw new \moodle_exception('workerfailed', 'local_aiquizgen');
                    }
                    return trim($result);
                }
                usleep(100000);
            } while (true);
        } finally {
            if (!$finished) {
                proc_terminate($proc, 9);
            }
            proc_close($proc);
            @unlink($out);
            @unlink($err);
        }
    }

    public static function transcribe(\stored_file $file, string $language): string {
        $temp = $file->copy_content_to_temp();
        if (!$temp) {
            throw new \moodle_exception('workerfailed', 'local_aiquizgen');
        }
        try {
            return self::run(['transcribe', $temp, $language], 1800, 1024 * 1024);
        } finally {
            @unlink($temp);
        }
    }

    /** Optional local model may select evidence indices only, never supply displayed prose. */
    public static function rerank(string $question, array $candidates): ?array {
        if (!get_config('local_aiquizgen', 'enablelocalrerank')) {
            return null;
        }
        $input = make_request_directory() . '/lecture-query-' . bin2hex(random_bytes(8)) . '.json';
        try {
            $payload = json_encode(['question' => $question, 'candidates' => array_column($candidates, 'text')],
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (file_put_contents($input, $payload, LOCK_EX) === false) {
                return null;
            }
            $data = json_decode(self::run(['answer', $input], 25, 8192), true, 16, JSON_THROW_ON_ERROR);
            return is_array($data) && isset($data['indices']) && is_array($data['indices']) ? $data['indices'] : null;
        } catch (\Throwable $e) {
            // Fall back to clearly labelled lexical matches, without logging the question or excerpts.
            return null;
        } finally {
            @unlink($input);
        }
    }
}
