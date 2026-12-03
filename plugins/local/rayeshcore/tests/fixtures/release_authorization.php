<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

use local_rayeshcore\artifact_registry;
use local_rayeshcore\release_authorization;
use local_rayeshcore\source_registry;

define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/questionlib.php');

if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    throw new RuntimeException('Run this fixture only in the isolated Rayesh qualification instance.');
}
if (!class_exists(release_authorization::class)) {
    fwrite(STDERR, "Moodle cannot separately approve and authorize an exact release.\n");
    exit(1);
}

$expectfailure = static function (callable $call, string $code): void {
    try {
        $call();
    } catch (moodle_exception $exception) {
        if ($exception->errorcode !== $code) {
            throw $exception;
        }
        return;
    }
    throw new RuntimeException("Expected $code.");
};

$generator = \core\test\testing_util::get_data_generator();
$admin = get_admin();
\core\session\manager::set_user($admin);
$suffix = bin2hex(random_bytes(5));
$course = $generator->create_course(['shortname' => 'rayesh-release-' . $suffix]);
$othercourse = $generator->create_course(['shortname' => 'rayesh-release-other-' . $suffix]);
$author = $generator->create_user(['username' => 'rayesh-release-author-' . $suffix]);
$reviewer = $generator->create_user(['username' => 'rayesh-release-reviewer-' . $suffix]);
$publisher = $generator->create_user(['username' => 'rayesh-release-publisher-' . $suffix]);
$context = context_course::instance($course->id);
$roles = [
    $reviewrole = create_role('Synthetic reviewer', 'rayeshreviewer' . $suffix, ''),
    $publishrole = create_role('Synthetic releaser', 'rayeshreleaser' . $suffix, ''),
];

try {
    foreach ([$author, $reviewer, $publisher] as $user) {
        $generator->enrol_user($user->id, $course->id, 'editingteacher');
    }
    foreach ([$reviewer->id => $reviewrole, $publisher->id => $publishrole] as $userid => $roleid) {
        role_assign($roleid, $userid, $context->id);
    }
    assign_capability('local/rayeshcore:release', CAP_PROHIBIT, $reviewrole, $context->id);
    assign_capability('local/rayeshcore:approve', CAP_PROHIBIT, $publishrole, $context->id);
    reload_all_capabilities();
    $module = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => 'lecture.txt']);
    $filecontext = context_module::instance($module->cmid);
    $file = get_file_storage()->get_file($filecontext->id, 'mod_resource', 'content', 0, '/', 'lecture.txt');
    $bank = \core_question\local\bank\question_bank_helper::create_default_open_instance($course, 'Release bank');
    $otherbank = \core_question\local\bank\question_bank_helper::create_default_open_instance($othercourse, 'Other bank');
    $category = question_get_default_category(context_module::instance($bank->id)->id, true);
    $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 0], 'id, section', MUST_EXIST);
    $section2 = course_create_section($course->id);
    $group = $generator->create_group(['courseid' => $course->id]);
    $foreigngroup = $generator->create_group(['courseid' => $othercourse->id]);

    \core\session\manager::set_user($author);
    $source = source_registry::register($course->id, $module->cmid, $file->get_id());
    $package = artifact_registry::create_package($course->id, 'Practice materials');
    $artifact = artifact_registry::create_artifact($course->id, $package->id, 'quiz', 'Practice draft');
    $candidate = [
        'kind' => 'quiz_draft',
        'sourceRevisionId' => (int) $source->id,
        'questions' => [['qtype' => 'truefalse', 'questiontext' => 'Stored question']],
    ];
    $revision = artifact_registry::add_revision($course->id, $artifact->id, $candidate, [(int) $source->id]);
    $settings = [
        'title' => 'Authorized practice quiz',
        'sectionid' => (int) $section->id,
        'bankcmid' => (int) $bank->id,
        'purpose' => 'practice',
        'groupid' => (int) $group->id,
        'timeopen' => 0,
        'timeclose' => 0,
        'timelimit' => 300,
        'attempts' => 2,
        'grade' => 0,
    ];

    \core\session\manager::set_user($publisher);
    $expectfailure(
        static fn() => release_authorization::approve($course->id, $revision->id, $revision->contenthash),
        'nopermissions',
    );
    $expectfailure(static fn() => release_authorization::authorize($course->id, $revision->id, $settings), 'releaseunapproved');
    \core\session\manager::set_user($reviewer);
    $expectfailure(static fn() => release_authorization::authorize($course->id, $revision->id, $settings), 'nopermissions');
    $expectfailure(static fn() => release_authorization::approve($course->id, $revision->id, str_repeat('0', 64)), 'releasechanged');
    $approval = release_authorization::approve($course->id, $revision->id, $revision->contenthash);
    if ((int) $approval->approvedby !== (int) $reviewer->id || $approval->contenthash !== $revision->contenthash
            || (int) $approval->revisionid !== (int) $revision->id || (int) $approval->timecreated <= 0) {
        throw new RuntimeException('The Approval does not identify the exact reviewer and draft.');
    }

    \core\session\manager::set_user($publisher);
    $expectfailure(static fn() => release_authorization::authorize($course->id, $revision->id, array_replace(
        $settings,
        ['bankcmid' => (int) $otherbank->id],
    )), 'releasedestination');
    $expectfailure(static fn() => release_authorization::authorize($course->id, $revision->id, array_replace(
        $settings,
        ['groupid' => (int) $foreigngroup->id],
    )), 'releasedestination');
    $expectfailure(static fn() => release_authorization::authorize($course->id, $revision->id, array_replace(
        $settings,
        ['grade' => 10],
    )), 'releaseinvalid');
    foreach ([23.456781, 0.000001] as $grade) {
        $expectfailure(static fn() => release_authorization::authorize($course->id, $revision->id, array_replace(
            $settings,
            ['purpose' => 'graded', 'grade' => $grade],
        )), 'releaseinvalid');
    }
    $exactgrade = release_authorization::authorize($course->id, $revision->id, array_replace(
        $settings,
        ['purpose' => 'graded', 'grade' => 0.00001],
    ));
    if (release_authorization::for_publication($course->id, $exactgrade->id)['settings']['grade'] !== 0.00001) {
        throw new RuntimeException('The smallest native Gradebook value must survive authorization.');
    }
    $expectfailure(static fn() => release_authorization::authorize($course->id, $revision->id, [
        ...$settings,
        'questions' => [['questiontext' => 'Unapproved browser replacement']],
    ]), 'releaseinvalid');
    $authorization = release_authorization::authorize($course->id, $revision->id, $settings);
    $same = release_authorization::authorize($course->id, $revision->id, $settings);
    $changed = release_authorization::authorize(
        $course->id,
        $revision->id,
        array_replace($settings, ['sectionid' => (int) $section2->id]),
    );
    $release = release_authorization::for_publication($course->id, $authorization->id);
    if ((int) $authorization->id !== (int) $same->id || (int) $authorization->id === (int) $changed->id
            || (int) $authorization->authorizedby !== (int) $publisher->id
            || (int) $authorization->approvalid !== (int) $approval->id
            || $release['revision']->payloadjson !== $revision->payloadjson
            || $release['settings']['categoryid'] !== (int) $category->id
            || $release['settings']['feedback'] !== 'after_attempt'
            || $release['sectionnum'] !== (int) $section->section) {
        throw new RuntimeException('The authorization did not bind the exact approved content and destination.');
    }

    \core\session\manager::set_user($admin);
    $subsection = $generator->create_module('subsection', ['course' => $course->id, 'section' => $section2->section]);
    $delegated = get_fast_modinfo($course->id)->get_cm($subsection->cmid)->get_delegated_section_info();
    $sectionsettings = array_replace($settings, ['sectionid' => (int) $section2->id]);
    $restrictions = json_encode(\core_availability\tree::get_root_json([
        \availability_group\condition::get_json($group->id),
    ]), JSON_THROW_ON_ERROR);
    $subsectionsettings = array_replace($settings, ['sectionid' => (int) $delegated->id]);
    foreach ([['visible' => 0], ['visible' => 1, 'availability' => $restrictions]] as $sectionupdate) {
        \core\session\manager::set_user($admin);
        course_update_section($course, $section2, $sectionupdate);
        \core\session\manager::set_user($publisher);
        $options = release_authorization::destination_options($course->id);
        if (isset($options['sections'][$section2->id]) || isset($options['sections'][$delegated->id])) {
            throw new RuntimeException('A teacher-visible hidden or restricted section was offered for release.');
        }
        $expectfailure(static fn() => release_authorization::authorize($course->id, $revision->id, $sectionsettings), 'releasedestination');
        $expectfailure(static fn() => release_authorization::authorize($course->id, $revision->id, $subsectionsettings), 'releasedestination');
        $expectfailure(static fn() => release_authorization::for_publication($course->id, $changed->id), 'releasedestination');
    }
    \core\session\manager::set_user($admin);
    course_update_section($course, $section2, ['availability' => json_encode(\core_availability\tree::get_root_json([]))]);
    \core\session\manager::set_user($publisher);
    release_authorization::for_publication($course->id, $changed->id);
    release_authorization::authorize($course->id, $revision->id, $subsectionsettings);

    \core\session\manager::set_user($author);
    $expectfailure(static fn() => release_authorization::for_publication($course->id, $authorization->id), 'releasedestination');
    \core\session\manager::set_user($admin);
    assign_capability('moodle/question:add', CAP_PROHIBIT, $publishrole, context_module::instance($bank->id)->id);
    reload_all_capabilities();
    \core\session\manager::set_user($publisher);
    $expectfailure(static fn() => release_authorization::for_publication($course->id, $authorization->id), 'nopermissions');
    \core\session\manager::set_user($admin);
    unassign_capability('moodle/question:add', $publishrole, context_module::instance($bank->id)->id);
    reload_all_capabilities();

    \core\session\manager::set_user($author);
    $new = artifact_registry::add_revision($course->id, $artifact->id, $candidate, [(int) $source->id]);
    \core\session\manager::set_user($publisher);
    $expectfailure(static fn() => release_authorization::for_publication($course->id, $authorization->id), 'releasechanged');
    $expectfailure(static fn() => release_authorization::authorize($course->id, $new->id, $settings), 'releaseunapproved');
    echo "Release Authorization fixture passed.\n";
} finally {
    \core\session\manager::set_user($admin);
    foreach ($DB->get_records('local_rayeshcore_packages', ['courseid' => $course->id]) as $package) {
        foreach ($DB->get_records('local_rayeshcore_artifacts', ['packageid' => $package->id]) as $artifact) {
            foreach ($DB->get_records('local_rayeshcore_artifact_revs', ['artifactid' => $artifact->id]) as $revision) {
                foreach ($DB->get_records('local_rayeshcore_approvals', ['revisionid' => $revision->id]) as $approval) {
                    $DB->delete_records('local_rayeshcore_release_auths', ['approvalid' => $approval->id]);
                    $DB->delete_records('local_rayeshcore_approvals', ['id' => $approval->id]);
                }
                $DB->delete_records('local_rayeshcore_artifact_revs', ['id' => $revision->id]);
            }
            $DB->delete_records('local_rayeshcore_artifacts', ['id' => $artifact->id]);
        }
        $DB->delete_records('local_rayeshcore_packages', ['id' => $package->id]);
    }
    $DB->delete_records_select('local_rayeshcore_source_links',
        'sourceid IN (SELECT id FROM {local_rayeshcore_source_revs} WHERE courseid = ?)', [$course->id]);
    $DB->delete_records('local_rayeshcore_source_revs', ['courseid' => $course->id]);
    delete_course($course, false);
    delete_course($othercourse, false);
    foreach ($roles as $roleid) {
        delete_role($roleid);
    }
    foreach ([$author, $reviewer, $publisher] as $user) {
        delete_user($user);
    }
}
