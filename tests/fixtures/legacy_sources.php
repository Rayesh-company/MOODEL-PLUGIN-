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
if (!\local_aiquizgen\legacy_workflow::available()) {
    throw new RuntimeException('The legacy source fixture requires the standalone quiz plugin installation.');
}

$CFG->forced_plugin_settings['local_aiquizgen']['ai_engine'] = 'disabled';
$generator = \core\test\testing_util::get_data_generator();
\core\session\manager::set_user(get_admin());
$suffix = bin2hex(random_bytes(5));
$course = $generator->create_course(['shortname' => 'rayesh-legacy-sources-' . $suffix]);
$othercourse = $generator->create_course(['shortname' => 'rayesh-other-sources-' . $suffix]);
$teacher = $generator->create_user(['username' => 'rayesh-legacy-source-' . $suffix]);

try {
    $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
    $generator->enrol_user($teacher->id, $othercourse->id, 'editingteacher');
    $resource = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => 'notes.txt']);
    $othersource = $generator->create_module('resource', ['course' => $othercourse->id, 'defaultfilename' => 'other-notes.txt']);
    $folder = $generator->create_module('folder', ['course' => $course->id]);
    $resourcecontext = \context_module::instance($resource->cmid);
    $foldercontext = \context_module::instance($folder->cmid);
    $storage = get_file_storage();
    $notes = $storage->get_file($resourcecontext->id, 'mod_resource', 'content', 0, '/', 'notes.txt');
    $othernotes = $storage->get_file(
        \context_module::instance($othersource->cmid)->id,
        'mod_resource',
        'content',
        0,
        '/',
        'other-notes.txt',
    );
    $description = $storage->create_file_from_string([
        'contextid' => $resourcecontext->id,
        'component' => 'mod_resource',
        'filearea' => 'intro',
        'itemid' => 0,
        'filepath' => '/',
        'filename' => 'description.txt',
    ], 'Activity description.');
    $blank = $storage->create_file_from_string([
        'contextid' => $foldercontext->id,
        'component' => 'mod_folder',
        'filearea' => 'content',
        'itemid' => 0,
        'filepath' => '/examples/',
        'filename' => 'blank.txt',
    ], " \n");
    \core\session\manager::set_user($teacher);

    $list = static fn(): array => array_map('intval', array_column(
        \local_aiquizgen\external\scan_resources::execute($course->id)['files'],
        'id',
    ));
    if ($list() !== [(int) $notes->get_id(), (int) $blank->get_id()]) {
        throw new RuntimeException('The teacher could not select the expected File and nested Folder file.');
    }

    $generate = static fn(array $files): array => \local_aiquizgen\external\generate_questions::execute(
        $course->id,
        'Use the course notes.',
        $files,
        3,
        'analytical',
        ['multichoice'],
        'en',
    );
    $expecterror = static function (callable $call, string $code): void {
        try {
            $call();
        } catch (\moodle_exception $error) {
            if ($error->errorcode !== $code) {
                throw new RuntimeException("Expected $code but received {$error->errorcode}.", 0, $error);
            }
            return;
        }
        throw new RuntimeException("Expected failure $code.");
    };

    $expecterror(static fn() => $generate([$notes->get_id(), $blank->get_id()]), 'source_extraction_failed');
    if ($DB->record_exists('local_aiquizgen_sessions', ['courseid' => $course->id])) {
        throw new RuntimeException('An unreadable selection created a generation session.');
    }
    $expecterror(static fn() => $generate([]), 'source_required');
    if ($DB->record_exists('local_aiquizgen_sessions', ['courseid' => $course->id])) {
        throw new RuntimeException('An empty source selection created a generation session.');
    }
    $resolve = static fn(stored_file $file): array => \local_aiquizgen\course_source_files::resolve(
        $course->id,
        [$file->get_id()],
    );
    $expecterror(static fn() => $resolve($othernotes), 'source_unavailable');
    $expecterror(static fn() => $resolve($description), 'source_unavailable');
    $expecterror(static fn() => $generate([$notes->get_id()]), 'ai_route_unconfigured');

    $role = $DB->get_record('role', ['shortname' => 'editingteacher'], 'id', MUST_EXIST);
    assign_capability('mod/folder:view', CAP_PROHIBIT, $role->id, $foldercontext->id, true);
    reload_all_capabilities();
    if ($list() !== [(int) $notes->get_id()]) {
        throw new RuntimeException('The resource list did not reflect the updated Folder permission.');
    }
    $expecterror(static fn() => $resolve($blank), 'source_unavailable');
    echo "Legacy source fixture passed.\n";
} finally {
    \core\session\manager::set_user(get_admin());
    $DB->delete_records('local_aiquizgen_sessions', ['courseid' => $course->id]);
    delete_course($course, false);
    delete_course($othercourse, false);
    delete_user($teacher);
}
