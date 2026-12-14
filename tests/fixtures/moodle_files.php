<?php
// This helper creates and modifies synthetic activities on the disposable Moodle fixture only.
if (PHP_SAPI !== 'cli' || $argc < 3 || $argc > 4) {
    exit(1);
}
define('CLI_SCRIPT', true);
require $argv[1];
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->libdir . '/filelib.php');

if (parse_url($CFG->wwwroot, PHP_URL_HOST) !== '127.0.0.1' || !$CFG->noemailever) {
    exit(2);
}
if (in_array($argv[2], ['export-state', 'deny-release', 'allow-release', 'show-export', 'hide-export'], true) && isset($argv[3])) {
    $cm = get_coursemodule_from_id('resource', (int) $argv[3], 0, false, MUST_EXIST);
    $context = context_module::instance($cm->id);
    if ($argv[2] !== 'export-state') {
        if (!str_starts_with($cm->name, 'Moodle File export fixture ')) {
            exit(4);
        }
        if (in_array($argv[2], ['show-export', 'hide-export'], true)) {
            \core_courseformat\formatactions::cm($cm->course)->set_visibility($cm->id, $argv[2] === 'show-export' ? 1 : 0);
        } else {
            $editingrole = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
            if ($argv[2] === 'deny-release') {
                assign_capability('moodle/course:activityvisibility', CAP_PROHIBIT, $editingrole, $context->id, true);
            } else {
                unassign_capability('moodle/course:activityvisibility', $editingrole, $context->id);
            }
        }
        exit;
    }
    $files = get_file_storage()->get_area_files($context->id, 'mod_resource', 'content', 0, 'id', false);
    echo json_encode([
        'visible' => (int) $cm->visible, 'section' => (int) $cm->section, 'course' => (int) $cm->course,
        'hashes' => array_values(array_map(static fn($file) => $file->get_contenthash(), $files)),
    ]) . PHP_EOL;
    exit;
}
$coursea = $DB->get_record('course', ['idnumber' => 'plus-a'], '*', MUST_EXIST);
$courseb = $DB->get_record('course', ['idnumber' => 'plus-b'], '*', MUST_EXIST);
function fixture_activity($course, string $kind, string $key): int {
    global $DB;
    $existing = $DB->get_field('course_modules', 'id', ['course' => $course->id, 'idnumber' => $key]);
    if ($existing) {
        return (int) $existing;
    }
    $params = (object) [
        'modulename' => $kind, 'module' => $DB->get_field('modules', 'id', ['name' => $kind], MUST_EXIST),
        'course' => $course->id, 'section' => 0, 'visible' => 1, 'visibleoncoursepage' => 1,
        'name' => "$key synthetic course material", 'intro' => '', 'introformat' => FORMAT_HTML,
        'cmidnumber' => $key, 'files' => 0, 'display' => 0, 'displayoptions' => '',
        'printintro' => 0, 'showsize' => 0, 'showtype' => 0, 'showdate' => 0,
        'showexpanded' => 1, 'showdownloadfolder' => 1, 'forcedownload' => 1,
    ];
    return add_moduleinfo($params, $course)->coursemodule;
}
function fixture_file(int $cmid, string $kind, string $path, string $name, ?string $body, string $mimetype = 'text/plain'): void {
    $fs = get_file_storage();
    $context = context_module::instance($cmid);
    $component = "mod_$kind";
    $old = $fs->get_file($context->id, $component, 'content', 0, $path, $name);
    if ($old && $body !== null && $old->get_content() === $body) {
        return;
    }
    if ($old) {
        $old->delete();
    }
    if ($body !== null) {
        $fs->create_file_from_string([
            'contextid' => $context->id, 'component' => $component, 'filearea' => 'content', 'itemid' => 0,
            'filepath' => $path, 'filename' => $name, 'mimetype' => $mimetype, 'sortorder' => 1,
        ], $body);
    }
}
$moda = fixture_activity($coursea, 'resource', 'mplus-fixture-file');
$folder = fixture_activity($coursea, 'folder', 'mplus-fixture-folder');
$modb = fixture_activity($courseb, 'resource', 'mplus-fixture-file');
$role = $DB->get_field('role', 'id', ['shortname' => str_ends_with($argv[2], '-editor') ? 'editingteacher' : 'teacher'], MUST_EXIST);
$context = context_module::instance($moda);

$qualificationfiles = [
    'pdf-at-limit' => ['qualification-limit.pdf', 'application/pdf'],
    'pdf-over-bytes' => ['qualification-over-bytes.pdf', 'application/pdf'],
    'pdf-over-pages' => ['qualification-over-pages.pdf', 'application/pdf'],
    'pdf-mixed' => ['qualification-mixed.pdf', 'application/pdf'],
    'media-at-limit' => ['qualification-limit.wav', 'audio/wav'],
    'media-over-bytes' => ['qualification-over-bytes.wav', 'audio/wav'],
    'media-over-duration' => ['qualification-over-duration.wav', 'audio/wav'],
    'media-mixed' => ['qualification-mixed.m4a', 'audio/mp4'],
];
if (in_array($argv[2], ['qualification-file', 'qualification-clean'], true)) {
    $files = fixture_activity($coursea, 'folder', 'mplus-qualification-files');
    if ($argv[2] === 'qualification-clean') {
        foreach ($qualificationfiles as [$name, $mime]) {
            fixture_file($files, 'folder', '/', $name, null, $mime);
        }
    } else {
        $type = $argv[3] ?? '';
        if (!isset($qualificationfiles[$type])) {
            exit(3);
        }
        $body = stream_get_contents(STDIN, 64 * 1024 * 1024 + 2);
        if (!$body || strlen($body) > 64 * 1024 * 1024 + 1) {
            exit(5);
        }
        [$name, $mime] = $qualificationfiles[$type];
        fixture_file($files, 'folder', '/', $name, $body, $mime);
    }
    exit;
}

switch ($argv[2]) {
    case 'seed-media':
        $body = stream_get_contents(STDIN);
        if (!$body) {
            exit(5);
        }
        fixture_file($moda, 'resource', '/', 'clip-coverage.m4a', $body, 'audio/mp4');
        break;
    case 'seed-pdf':
        $body = stream_get_contents(STDIN);
        if (!$body) {
            exit(5);
        }
        fixture_file($moda, 'resource', '/', 'page-coverage.pdf', $body, 'application/pdf');
        break;
    case 'seed':
        fixture_file($moda, 'resource', '/', 'geometry.txt', 'مجموع زاویه‌های مثلث');
        fixture_file($folder, 'folder', '/Week 1/', 'worksheet.txt', 'Folder worksheet');
        fixture_file($modb, 'resource', '/', 'other.txt', 'Other course');
        unassign_capability('mod/resource:view', $role, $context->id);
        break;
    case 'restrict':
    case 'restrict-editor':
        assign_capability('mod/resource:view', CAP_PROHIBIT, $role, $context->id, true);
        break;
    case 'restore':
    case 'restore-editor':
        unassign_capability('mod/resource:view', $role, $context->id);
        break;
    case 'replace':
        fixture_file($moda, 'resource', '/', 'geometry.txt', 'Replacement revision');
        break;
    default:
        exit(3);
}
echo "Synthetic Moodle File and Folder fixture updated.\n";
