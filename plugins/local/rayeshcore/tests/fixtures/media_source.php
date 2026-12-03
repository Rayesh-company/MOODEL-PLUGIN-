<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\media_source;
use local_rayeshcore\source_lifecycle;
use local_rayeshcore\source_registry;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');

if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    throw new RuntimeException('Run this fixture only in the isolated Rayesh qualification instance.');
}

$assertdenied = static function (callable $call, string $code): void {
    try {
        $call();
    } catch (moodle_exception $exception) {
        if ($exception->errorcode === $code) {
            return;
        }
        throw $exception;
    }
    throw new RuntimeException("Expected $code.");
};
$wave = static function (int $samples, int $rate = 16000): string {
    $data = str_repeat("\x00\x00", $samples);
    $wave = 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16) . 'data' . pack('V', strlen($data)) . $data;
    return 'RIFF' . pack('V', strlen($wave)) . $wave;
};
$generator = \core\test\testing_util::get_data_generator();
$admin = get_admin();
\core\session\manager::set_user($admin);
$course = $generator->create_course();
$other = $generator->create_course();
$teacher = $generator->create_user();
$student = $generator->create_user();
$generator->enrol_user($teacher->id, $course->id, 'editingteacher');
$generator->enrol_user($teacher->id, $other->id, 'editingteacher');
$generator->enrol_user($student->id, $course->id, 'student');

try {
    $add = static function (string $name, string $data) use ($generator, $course, $admin, $teacher): array {
        \core\session\manager::set_user($admin);
        $module = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => $name]);
        $storage = get_file_storage();
        $contextid = context_module::instance($module->cmid)->id;
        $storage->get_file($contextid, 'mod_resource', 'content', 0, '/', $name)->delete();
        $file = $storage->create_file_from_string([
            'contextid' => $contextid, 'component' => 'mod_resource', 'filearea' => 'content', 'itemid' => 0,
            'filepath' => '/', 'filename' => $name, 'mimetype' => 'audio/wav', 'sortorder' => 1,
        ], $data);
        \core\session\manager::set_user($teacher);
        return [$module, source_registry::register($course->id, $module->cmid, $file->get_id())];
    };
    $bytes = 0;
    $calls = 0;
    $receive = static function (int $courseid, int $sourceid) use (&$bytes, &$calls): array {
        return media_source::with_recording($courseid, $sourceid, static function (array $media) use (&$calls, &$bytes): array {
            $calls++;
            $bytes += strlen($media['file']->get_content());
            return $media;
        });
    };
    $valid = $wave(16000);
    [, $permitted] = $add('allowed.wav', $valid);
    $read = $receive($course->id, $permitted->id);
    if ($read['durationms'] !== 1000 || $read['size'] !== strlen($valid) || $read['file']->get_content() !== $valid) {
        throw new RuntimeException('The permitted WAV did not retain its exact bytes and sample duration.');
    }
    $assertdenied(static fn() => $receive($other->id, $permitted->id), 'sourceunavailable');
    \core\session\manager::set_user($student);
    $assertdenied(static fn() => $receive($course->id, $permitted->id), 'nopermissions');
    $aux = 'LIST' . pack('V', 4) . 'INFO';
    $metadatawave = 'RIFF' . pack('V', strlen($valid) - 8 + strlen($aux)) . substr($valid, 8, 28) . $aux . substr($valid, 36);
    foreach (['bad-rate.wav' => $wave(16000, 8000), 'truncated.wav' => substr($valid, 0, -1), 'metadata.wav' => $metadatawave,
            'too-long.wav' => $wave(61 * 16000), 'oversized.wav' => str_repeat('x', 2 * 1024 * 1024 + 1)] as $name => $data) {
        [, $invalid] = $add($name, $data);
        $assertdenied(static fn() => $receive($course->id, $invalid->id), 'mediaunsupported');
    }
    [$restricted, $hiddensource] = $add('restricted.wav', $valid);
    \core\session\manager::set_user($admin);
    set_coursemodule_visible($restricted->cmid, 0);
    \core\session\manager::set_user($teacher);
    $assertdenied(static fn() => $receive($course->id, $hiddensource->id), 'sourcewithdrawn');
    [$grouped, $groupsource] = $add('grouped.wav', $valid);
    \core\session\manager::set_user($admin);
    $group = $generator->create_group(['courseid' => $course->id]);
    $DB->set_field('course_modules', 'availability', json_encode(\core_availability\tree::get_root_json([
        \availability_group\condition::get_json($group->id),
    ]), JSON_THROW_ON_ERROR), ['id' => $grouped->cmid]);
    rebuild_course_cache($course->id, true);
    \core\session\manager::set_user($teacher);
    $assertdenied(static fn() => $receive($course->id, $groupsource->id), 'sourcewithdrawn');
    source_lifecycle::withdraw($course->id, $permitted->id);
    $assertdenied(static fn() => $receive($course->id, $permitted->id), 'sourcewithdrawn');
    if ($calls !== 1 || $bytes !== strlen($valid)) {
        throw new RuntimeException('A denied recording reached the synthetic transfer receiver.');
    }
    $corpus = getenv('RAYESH_FIXTURE_MEDIA_DIR');
    if ($corpus) {
        $manifest = json_decode(file_get_contents($corpus . '/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (['persian-geometry', 'mixed-gradient'] as $id) {
            $clip = array_column($manifest['recordings'], null, 'id')[$id];
            $recording = file_get_contents($corpus . '/' . $id . '.wav', length: media_source::MAX_BYTES + 1);
            [, $synthetic] = $add($id . '.wav', $recording);
            $media = $receive($course->id, $synthetic->id);
            if ($media['durationms'] !== $clip['durationMs'] || $media['size'] !== $clip['bytes']
                    || hash('sha256', $media['file']->get_content()) !== $clip['sha256']) {
                throw new RuntimeException('A generated speech recording failed the Moodle duration or content contract.');
            }
        }
    }
    echo "Moodle synthetic media eligibility fixture passed.\n";
} finally {
    \core\session\manager::set_user($admin);
    $DB->delete_records('local_rayeshcore_source_revs', ['courseid' => $course->id]);
    delete_course($course, false);
    delete_course($other, false);
    delete_user($student);
    delete_user($teacher);
}
