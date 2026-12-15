<?php
// Local fixture for checking real PDF Assistant behavior with a Moodle learner account.
define('CLI_SCRIPT', true);
require '/var/www/html/config.php';
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/group/lib.php');

if (!$CFG->noemailever || $CFG->wwwroot !== 'http://127.0.0.1:18880' || count($argv) < 3) {
    exit(2);
}
[, $mode, $tag] = $argv;
if (!preg_match('/^assistant-bench-[0-9]{10,14}$/', $tag)) {
    exit(2);
}
$course = $DB->get_record('course', ['idnumber' => 'plus-a'], '*', MUST_EXIST);
$teacher = $DB->get_record('user', ['username' => 'teacher.a'], '*', MUST_EXIST);
$student = $DB->get_record('user', ['username' => 'student.a'], '*', MUST_EXIST);
\core\session\manager::set_user($teacher);
$lookup = static fn($type) => $DB->get_record('course_modules',
    ['course' => $course->id, 'idnumber' => $tag . '-' . $type]);
$group = $DB->get_field('groups', 'id', ['idnumber' => $tag, 'courseid' => $course->id]);

if ($mode === 'attach') {
    $book = $argv[3] ?? '';
    $refs = [];
    $files = new \local_aiquizgen\moodle_plus_files($course);
    foreach ([131, 132] as $sourceid) {
        $ref = $DB->get_record('local_aiquizgen_mpsource', ['id' => $sourceid, 'courseid' => $course->id], '*', MUST_EXIST);
        $refs[] = $files->attach($book, $ref->cmid, $ref->storedfileid, $ref->contenthash);
    }
    echo json_encode(array_column($refs, 'id'), JSON_THROW_ON_ERROR);
    exit;
}
if (in_array($mode, ['review-scan', 'strip-review'], true)) {
    $cm = $lookup('mpassistant');
    $activity = $DB->get_record('mpassistant', ['id' => $cm->instance], '*', MUST_EXIST);
    $config = json_decode($activity->settingsjson, true, flags: JSON_THROW_ON_ERROR);
    $source = $config['sources'][0];
    if ($source['revision'] !== 'cb70fd767c609621ed75bc44b7af96f7fd3840d3') {
        throw new RuntimeException('Scan fixture revision differs from the checked scan');
    }
    $token = hash('sha256', $source['key'] . ':' . $source['revision']);
    $input = (object) [
        'instance' => $activity->id, 'course' => $course->id, 'mpbook' => $config['notebook'],
        'name' => $activity->name, 'welcome' => $config['welcome'], 'instructions' => $config['instructions'],
        'suggestions' => $config['suggestions'], 'uilanguage' => $config['language'],
        'selected' => [$token => 1], 'reading' => [$token => 1], 'excerpt' => [$token => 1],
        'restrictactivequiz' => $activity->restrictactivequiz,
    ];
    if ($mode === 'review-scan') {
        // Transcribed from the rendered original, without using the OCR candidate.
        $input->reviewed[$token] = "۳ | تنظیم‌کننده ولتاژ ........ ۸۵\n" .
            '۱۶ | در بایاس مستقیم، پیوند P−N از خود مقاومت بسیار کمی نشان داده و جریان را به خوبی هدایت می‌کند. ' .
            'حال آنکه در بایاس معکوس مقاومت پیوند بسیار بزرگ بوده و عملاً جریان بسیار کوچکی از آن عبور خواهد کرد.';
    }
    require_once($CFG->dirroot . '/mod/mpassistant/lib.php');
    if (!mpassistant_update_instance($input)) {
        throw new RuntimeException('Reviewed source fixture did not save');
    }
    exit;
}
if ($mode === 'hide' || $mode === 'revoke') {
    foreach ($mode === 'revoke' ? ['resource'] : ['resource', 'resource-aux', 'mpassistant'] as $type) {
        if ($cm = $lookup($type)) {
            \core_courseformat\formatactions::cm($course->id)->set_visibility($cm->id, 0);
        }
    }
    exit;
}
if ($mode === 'clean') {
    foreach (['mpassistant', 'resource', 'resource-aux'] as $type) {
        if ($cm = $lookup($type)) {
            $DB->delete_records('local_aiquizgen_mpsource', ['cmid' => $cm->id]);
            course_delete_module($cm->id, false);
        }
    }
    if ($group) {
        groups_delete_group($group);
    }
    exit;
}
if ($mode !== 'seed' || $group || count($argv) !== 5) {
    exit(2);
}

[, , , $book, $profile] = $argv;
$originalCmid = match($profile) {
    'electronics', 'electronics-adaptive', 'electronics-large', 'scan', 'mixed-native' => 165,
    'fa94' => 159,
    default => throw new InvalidArgumentException('Unknown benchmark PDF'),
};
$original = $DB->get_record('mpassistant', ['id' => get_coursemodule_from_id(
    'mpassistant', $originalCmid, $course->id, false, MUST_EXIST)->instance], '*', MUST_EXIST);
$config = json_decode($original->settingsjson, true, flags: JSON_THROW_ON_ERROR);
if (count($config['sources']) !== 1 || $config['sources'][0]['kind'] !== 'pdf') {
    throw new RuntimeException('Benchmark requires one linked PDF');
}
$fileRef = $DB->get_record('local_aiquizgen_mpsource', ['id' => $profile === 'scan' ? 132 : $config['sources'][0]['id'],
    'courseid' => $course->id], '*', MUST_EXIST);
$storage = get_file_storage();
$file = $storage->get_file_by_id($fileRef->storedfileid);
$expected = $profile === 'scan' ? 'cb70fd767c609621ed75bc44b7af96f7fd3840d3' : $config['sources'][0]['revision'];
if (!$file || $file->get_contenthash() !== $expected) {
    throw new RuntimeException('Benchmark source revision changed');
}

$group = groups_create_group((object)['courseid' => $course->id, 'name' => $tag, 'idnumber' => $tag]);
groups_add_member($group, $student->id);
groups_add_member($group, $teacher->id);
$availability = json_encode(['op' => '&', 'c' => [['type' => 'group', 'id' => (int)$group]], 'showc' => [false]]);
$module = static fn($type) => (object)[
    'module' => $DB->get_field('modules', 'id', ['name' => $type], MUST_EXIST),
    'modulename' => $type, 'course' => $course->id, 'section' => 0, 'visible' => 1,
    'visibleoncoursepage' => 1, 'name' => $tag . '-' . $type, 'cmidnumber' => $tag . '-' . $type,
    'availabilityconditionsjson' => $availability, 'intro' => '', 'introformat' => FORMAT_HTML, 'files' => 0,
    'display' => 0, 'displayoptions' => '', 'printintro' => 0, 'showsize' => 0, 'showtype' => 0, 'showdate' => 0,
];
$resource = add_moduleinfo($module('resource'), $course);
$filerecord = [
    'contextid' => context_module::instance($resource->coursemodule)->id, 'component' => 'mod_resource',
    'filearea' => 'content', 'itemid' => 0, 'filepath' => '/', 'filename' => $file->get_filename(),
    'mimetype' => 'application/pdf', 'sortorder' => 1,
];
if ($profile === 'electronics-large') {
    $filepath = '/tmp/' . $tag . '.pdf';
    if (!is_file($filepath) || filesize($filepath) <= 12 * 1024 * 1024
            || filesize($filepath) > 100 * 1024 * 1024) {
        throw new RuntimeException('Expected bounded large PDF fixture');
    }
    $filerecord['filename'] = 'large-electronics-benchmark.pdf';
    $copy = $storage->create_file_from_pathname($filerecord, $filepath);
} else {
    $copy = $storage->create_file_from_storedfile($filerecord, $file);
}
$ref = (new \local_aiquizgen\moodle_plus_files($course))->attach($book, $resource->coursemodule,
    $copy->get_id(), $copy->get_contenthash());
$input = $module('mpassistant');
$input->mpbook = $book;
$input->welcome = $input->suggestions = '';
$input->instructions = $config['instructions'];
$input->uilanguage = 'fa';
$input->answerpolicy = $profile === 'electronics-adaptive' ? 'adaptive' : 'source_only';
$input->messagelimit = 0;
$input->restrictactivequiz = 1;
$token = hash('sha256', 'file:' . $ref['id'] . ':' . $ref['revision']);
$input->selected[$token] = $input->excerpt[$token] = $input->reading[$token] = 1;
if ($profile === 'mixed-native') {
    $ref2 = $DB->get_record('local_aiquizgen_mpsource', ['id' => 126, 'courseid' => $course->id], '*', MUST_EXIST);
    $file2 = $storage->get_file_by_id($ref2->storedfileid);
    if (!$file2 || $file2->get_contenthash() !== '1c1f968f9b4918d27f51497dd769ea625a56f73d') {
        throw new RuntimeException('Unexpected second source revision');
    }
    $resource2 = $module('resource');
    $resource2->name = $resource2->cmidnumber = $tag . '-resource-aux';
    $resource2 = add_moduleinfo($resource2, $course);
    $copy2 = $storage->create_file_from_storedfile([
        'contextid' => context_module::instance($resource2->coursemodule)->id, 'component' => 'mod_resource',
        'filearea' => 'content', 'itemid' => 0, 'filepath' => '/', 'filename' => $file2->get_filename(),
        'mimetype' => 'application/pdf', 'sortorder' => 1,
    ], $file2);
    $linked = (new \local_aiquizgen\moodle_plus_files($course))->attach($book, $resource2->coursemodule,
        $copy2->get_id(), $copy2->get_contenthash());
    $token2 = hash('sha256', 'file:' . $linked['id'] . ':' . $linked['revision']);
    $input->selected[$token2] = $input->excerpt[$token2] = $input->reading[$token2] = 1;
}
$assistant = add_moduleinfo($input, $course);
echo json_encode(['cmid' => $assistant->coursemodule, 'sourceCmid' => $resource->coursemodule,
    'revision' => $copy->get_contenthash()], JSON_THROW_ON_ERROR);
