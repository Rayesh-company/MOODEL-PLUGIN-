<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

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

if (!class_exists(\local_rayeshcore\source_registry::class)) {
    fwrite(STDERR, "Studio cannot register an authorized Source Revision.\n");
    exit(1);
}

$generator = \core\test\testing_util::get_data_generator();
\core\session\manager::set_user(get_admin());
$suffix = bin2hex(random_bytes(5));
$course = $generator->create_course(['shortname' => 'rayesh-source-' . $suffix]);
$othercourse = $generator->create_course(['shortname' => 'rayesh-foreign-source-' . $suffix]);
$teacher = $generator->create_user(['username' => 'rayesh-ingest-' . $suffix]);
$generator->enrol_user($teacher->id, $course->id, 'editingteacher');
$generator->enrol_user($teacher->id, $othercourse->id, 'editingteacher');
$resource = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => 'notes.txt']);
$otherresource = $generator->create_module('resource', ['course' => $othercourse->id, 'defaultfilename' => 'foreign.txt']);
$cmcontext = \context_module::instance($resource->cmid);
$fs = get_file_storage();
$file = $fs->get_file($cmcontext->id, 'mod_resource', 'content', 0, '/', 'notes.txt');
$foreign = $fs->get_file(\context_module::instance($otherresource->cmid)->id, 'mod_resource', 'content', 0, '/', 'foreign.txt');
$wrongarea = $fs->create_file_from_string([
    'contextid' => $cmcontext->id,
    'component' => 'mod_resource',
    'filearea' => 'intro',
    'itemid' => 0,
    'filepath' => '/',
    'filename' => 'wrong-area.txt',
], 'Do not register intro files.');
\core\session\manager::set_user($teacher);

$expectfailure = static function (callable $operation, string $errorcode): void {
    try {
        $operation();
    } catch (\moodle_exception $error) {
        if ($error->errorcode !== $errorcode) {
            throw $error;
        }
        return;
    }
    throw new RuntimeException("Expected rejection with error code $errorcode.");
};

try {
    $listed = \local_rayeshcore\source_registry::list_resources($course->id);
    if (array_column($listed, 'fileid') !== [(int) $file->get_id()] || $listed[0]['state'] !== 'available') {
        throw new RuntimeException('The eligible File resource was not offered alone.');
    }
    $register = static fn(int $cmid, int $fileid) =>
        \local_rayeshcore\source_registry::register($course->id, $cmid, $fileid);

    $expectfailure(static fn() => $register($otherresource->cmid, $foreign->get_id()), 'sourceunavailable');
    $expectfailure(static fn() => $register($resource->cmid, $foreign->get_id()), 'sourceunavailable');
    $expectfailure(static fn() => $register($resource->cmid, $wrongarea->get_id()), 'sourceunavailable');

    $original = $register($resource->cmid, $file->get_id());
    $repeat = $register($resource->cmid, $file->get_id());
    if ((int) $original->id !== (int) $repeat->id || $original->coverage !== 'not_extracted'
        || $original->fingerprint !== hash('sha256', 'Test resource notes.txt file')) {
        throw new RuntimeException('Identical content did not reuse one immutable fingerprint.');
    }
    $resolve = static fn(int $revisionid) => \local_rayeshcore\source_registry::resolve($course->id, $revisionid);
    if ($resolve($original->id)->get_content() !== 'Test resource notes.txt file') {
        throw new RuntimeException('The saved revision did not resolve to its verified source bytes.');
    }

    $pdf = $fs->create_file_from_string([
        'contextid' => $cmcontext->id,
        'component' => 'mod_resource',
        'filearea' => 'content',
        'itemid' => 0,
        'filepath' => '/scans/',
        'filename' => 'attachment.pdf',
        'sortorder' => 0,
    ], '%PDF attachment fixture');
    $listed = \local_rayeshcore\source_registry::list_resources($course->id);
    if (array_column($listed, 'fileid') !== [(int) $file->get_id(), (int) $pdf->get_id()]) {
        throw new RuntimeException('Studio must list PDFs attached to an eligible File resource.');
    }
    $attachment = $register($resource->cmid, $pdf->get_id());
    if ($resolve($attachment->id)->get_id() !== $pdf->get_id()) {
        throw new RuntimeException('The attachment revision resolved to another file in the same activity.');
    }
    $pdf->delete();
    $expectfailure(static fn() => $resolve($attachment->id), 'sourcechanged');
    if ($resolve($original->id)->get_id() !== $file->get_id()) {
        throw new RuntimeException('The primary file must stay available after an attachment is removed.');
    }

    $file->delete();
    $replacement = $fs->create_file_from_string([
        'contextid' => $cmcontext->id,
        'component' => 'mod_resource',
        'filearea' => 'content',
        'itemid' => 0,
        'filepath' => '/',
        'filename' => 'notes.txt',
        'sortorder' => 1,
    ], 'Replacement notes.');
    $listed = \local_rayeshcore\source_registry::list_resources($course->id);
    if ($listed[0]['state'] !== 'changed') {
        throw new RuntimeException('Studio did not report the replacement content.');
    }
    $expectfailure(static fn() => $resolve($original->id), 'sourcechanged');
    $new = $register($resource->cmid, $replacement->get_id());
    if ((int) $new->id === (int) $original->id || $new->fingerprint === $original->fingerprint
        || $resolve($new->id)->get_content() !== 'Replacement notes.') {
        throw new RuntimeException('Replacement content did not receive a new immutable revision.');
    }

    $role = $DB->get_record('role', ['shortname' => 'editingteacher'], '*', MUST_EXIST);
    assign_capability('mod/resource:view', CAP_PROHIBIT, $role->id, $cmcontext->id, true);
    reload_all_capabilities();
    $expectfailure(static fn() => $resolve($new->id), 'sourceunavailable');
    if (\local_rayeshcore\source_registry::list_resources($course->id) !== []) {
        throw new RuntimeException('Studio still showed a File after module access was revoked.');
    }
    echo "Source Revision fixture passed.\n";
} finally {
    \core\session\manager::set_user(get_admin());
    $DB->delete_records('local_rayeshcore_source_revs', ['courseid' => $course->id]);
    delete_course($course, false);
    delete_course($othercourse, false);
    delete_user($teacher);
}
