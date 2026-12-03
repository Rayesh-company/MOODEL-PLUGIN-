<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\artifact_registry;
use local_rayeshcore\release_authorization;
use local_rayeshcore\source_lifecycle;
use local_rayeshcore\source_registry;
use local_rayeshcore\transcript_candidate;
use local_rayeshcore\transcript_editor;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');

if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    throw new RuntimeException('Run this fixture only in the isolated Moodle instance.');
}

$deny = static function (callable $call, string $code): void {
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
$admin = get_admin();
\core\session\manager::set_user($admin);
$generator = \core\test\testing_util::get_data_generator();
$suffix = bin2hex(random_bytes(6));
$course = $generator->create_course(['shortname' => 'transcript-review-' . $suffix]);
$author = $generator->create_user();
$reviewer = $generator->create_user();
$student = $generator->create_user();
$authorrole = create_role('Transcript fixture author', 'transcriptauthor' . $suffix, '');
$reviewerrole = create_role('Transcript fixture reviewer', 'transcriptreviewer' . $suffix, '');

try {
    $context = context_course::instance($course->id);
    $generator->enrol_user($author->id, $course->id, 'editingteacher');
    $generator->enrol_user($reviewer->id, $course->id, 'editingteacher');
    $generator->enrol_user($student->id, $course->id, 'student');
    assign_capability('local/rayeshcore:approve', CAP_PROHIBIT, $authorrole, $context->id);
    assign_capability('local/rayeshcore:manageartifacts', CAP_PROHIBIT, $reviewerrole, $context->id);
    role_assign($authorrole, $author->id, $context->id);
    role_assign($reviewerrole, $reviewer->id, $context->id);

    $filename = 'transcript-review.wav';
    $waveformat = 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16) . 'data' . pack('V', 32000);
    $wav = 'RIFF' . pack('V', strlen($waveformat) + 32000) . $waveformat . str_repeat("\x00", 32000);
    $module = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => $filename]);
    $storage = get_file_storage();
    $contextid = context_module::instance($module->cmid)->id;
    $storage->get_file($contextid, 'mod_resource', 'content', 0, '/', $filename)->delete();
    $file = $storage->create_file_from_string([
        'contextid' => $contextid, 'component' => 'mod_resource', 'filearea' => 'content', 'itemid' => 0,
        'filepath' => '/', 'filename' => $filename, 'mimetype' => 'audio/wav', 'sortorder' => 1,
    ], $wav);
    \core\session\manager::set_user($author);
    $source = source_registry::register($course->id, $module->cmid, $file->get_id());
    $package = artifact_registry::create_package($course->id, 'Transcript review fixture');
    $artifact = artifact_registry::create_artifact($course->id, $package->id, 'transcript', 'Mixed review fixture');
    $draft = transcript_candidate::revise_segments([
        'sourceRevisionId' => (int) $source->id, 'fingerprint' => $source->fingerprint, 'durationMs' => 1000,
        'requestedRange' => ['startMs' => 0, 'endMs' => 1000],
    ], [
        ['startMs' => 0, 'endMs' => 400, 'text' => 'شعاع و عدد پی', 'language' => 'fa', 'confidence' => 0.6],
        ['startMs' => 600, 'endMs' => 1000, 'text' => 'The radius of a circle', 'language' => 'en'],
    ]);
    $original = artifact_registry::add_revision($course->id, $artifact->id, $draft, [(int) $source->id]);
    $fields = [
        'segment0text' => 'شعاع دایره و عدد پی', 'segment0language' => 'fa',
        'segment1text' => 'The radius r of a circle', 'segment1language' => 'en',
        'gap0text' => 'فرمول مساحت', 'gap0language' => 'fa',
    ];
    $deny(static fn() => release_authorization::approve($course->id, $original->id, $original->contenthash, 'transcript'),
        'nopermissions');

    \core\session\manager::set_user($reviewer);
    if (transcript_editor::read($course->id, $original->id)['draft'] !== $draft) {
        throw new RuntimeException('The independent reviewer cannot resume the original revision.');
    }
    $deny(static fn() => transcript_editor::save($course->id, $original->id, $fields), 'nopermissions');
    $deny(static fn() => release_authorization::approve($course->id, $original->id, $original->contenthash, 'transcript'),
        'transcriptneedsreview');

    \core\session\manager::set_user($author);
    $deny(static fn() => transcript_editor::save($course->id, $original->id, $fields + ['segment0startMs' => '390']),
        'processinginvalid');
    $corrected = transcript_editor::save($course->id, $original->id, $fields);
    $deny(static fn() => transcript_editor::save($course->id, $original->id, $fields), 'draftedit_conflict');

    \core\session\manager::set_user($reviewer);
    $view = transcript_editor::read($course->id, $corrected->id);
    $review = $view['draft'];
    $segments = $review['segments'];
    if (count($segments) !== 3 || $segments[0]['endMs'] !== 400 || $segments[1]['startMs'] !== 400 || $segments[1]['endMs'] !== 600
            || $segments[2]['startMs'] !== 600 || $segments[2]['language'] !== 'en' || $segments[2]['text'] !== $fields['segment1text']
            || $review['coverage']['missingRanges'] || isset($segments[0]['confidence'])
            || $review['fingerprint'] !== $source->fingerprint || $review['sourceRevisionId'] !== (int) $source->id
            || count(transcript_editor::history($view['revision'])) !== 2) {
        throw new RuntimeException('Saved transcript corrections lost timestamps, text, provenance or revision history.');
    }
    $deny(static fn() => release_authorization::approve($course->id, $original->id, $original->contenthash, 'transcript'),
        'releasechanged');
    $deny(static fn() => release_authorization::approve($course->id, $corrected->id, $original->contenthash, 'transcript'),
        'releasechanged');
    $approved = release_authorization::approve($course->id, $corrected->id, $corrected->contenthash, 'transcript');
    $accepted = release_authorization::approved_transcript($course->id, $corrected->id);
    if ((int) $approved->approvedby !== (int) $reviewer->id || $approved->contenthash !== $corrected->contenthash
            || (int) $accepted['approval']->id !== (int) $approved->id || $accepted['draft'] !== $review) {
        throw new RuntimeException('The approval did not bind the exact corrected transcript and reviewer.');
    }
    $deny(static fn() => release_authorization::authorize($course->id, $corrected->id, []), 'artifactunavailable');

    \core\session\manager::set_user($student);
    $deny(static fn() => transcript_editor::read($course->id, $corrected->id), 'nopermissions');
    \core\session\manager::set_user($author);
    source_lifecycle::withdraw($course->id, $source->id);
    $deny(static fn() => release_authorization::approved_transcript($course->id, $corrected->id), 'sourcewithdrawn');
    echo "Transcript review preserved recording provenance, corrections across users, and exact independent approval.\n";
} finally {
    \core\session\manager::set_user($admin);
    if (isset($artifact)) {
        $revisions = $DB->get_fieldset_select('local_rayeshcore_artifact_revs', 'id', 'artifactid = ?', [$artifact->id]);
        $DB->delete_records_list('local_rayeshcore_approvals', 'revisionid', $revisions);
        $DB->delete_records_list('local_rayeshcore_source_links', 'revisionid', $revisions);
        $DB->delete_records('local_rayeshcore_artifact_revs', ['artifactid' => $artifact->id]);
        $DB->delete_records('local_rayeshcore_artifacts', ['id' => $artifact->id]);
    }
    $DB->delete_records('local_rayeshcore_packages', ['courseid' => $course->id]);
    $DB->delete_records('local_rayeshcore_source_revs', ['courseid' => $course->id]);
    delete_course($course, false);
    delete_role($authorrole);
    delete_role($reviewerrole);
    foreach ([$author, $reviewer, $student] as $user) {
        delete_user($user);
    }
}
