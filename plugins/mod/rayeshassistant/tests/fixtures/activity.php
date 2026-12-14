<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\artifact_registry;
use local_rayeshcore\course_knowledge;
use local_rayeshcore\release_authorization;
use local_rayeshcore\source_lifecycle;
use local_rayeshcore\source_registry;
use local_rayeshcore\transcript_candidate;
use local_rayeshcore\transcript_editor;
use local_rayeshcore\transcript_publication;
use mod_rayeshassistant\activity;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/mod/rayeshassistant/lib.php');

if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    throw new RuntimeException('Run this fixture only in the isolated Moodle environment.');
}

$assert = static function (bool $valid, string $message): void {
    if (!$valid) {
        throw new RuntimeException($message);
    }
};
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
$http = static function (CurlHandle $client, moodle_url $url): string {
    curl_setopt_array($client, [CURLOPT_HTTPGET => true, CURLOPT_URL => $url->out(false), CURLOPT_FOLLOWLOCATION => false]);
    $result = curl_exec($client);
    if ($result === false) {
        throw new RuntimeException('The isolated Moodle HTTP request failed.');
    }
    return $result;
};
$login = static function (stdClass $user, string $password) use ($assert, $http): CurlHandle {
    $client = curl_init();
    curl_setopt_array($client, [
        CURLOPT_CONNECT_TO => ['127.0.0.1:8093:127.0.0.1:80'],
        CURLOPT_COOKIEFILE => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
    ]);
    $body = $http($client, new moodle_url('/login/index.php'));
    preg_match('/<input[^>]+name="logintoken"[^>]+value="([^"]+)"/i', $body, $match);
    $assert(!empty($match[1]), 'Native Moodle login did not provide a session token.');
    curl_setopt_array($client, [
        CURLOPT_POST => true, CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_POSTFIELDS => http_build_query(['username' => $user->username, 'password' => $password, 'logintoken' => $match[1]]),
    ]);
    $assert(curl_exec($client) !== false && !str_contains((string) curl_getinfo($client, CURLINFO_EFFECTIVE_URL), '/login/index.php'),
        'The isolated actor did not sign in.');
    return $client;
};

$generator = \core\test\testing_util::get_data_generator();
$admin = get_admin();
\core\session\manager::set_user($admin);
$password = bin2hex(random_bytes(18)) . 'Aa9!';
$course = $generator->create_course(['shortname' => 'assistant-fixture-' . bin2hex(random_bytes(6))]);
$foreign = $generator->create_course();
$teacher = $generator->create_user(['password' => $password]);
$noconfigure = $generator->create_user(['password' => $password]);
$noadd = $generator->create_user(['password' => $password]);
$member = $generator->create_user(['password' => $password]);
$outsider = $generator->create_user(['password' => $password]);
$roles = [];
$group = $generator->create_group(['courseid' => $course->id]);
$native = $DB->get_record('modules', ['name' => 'rayeshassistant'], '*', MUST_EXIST);
$storage = get_file_storage();
$waveformat = 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16) . 'data' . pack('V', 32000);
$wav = 'RIFF' . pack('V', strlen($waveformat) + 32000) . $waveformat . str_repeat("\x00", 32000);
$fingerprint = hash('sha256', $wav);
$CFG->forced_plugin_settings['local_rayeshcore']['synthetic_media_enabled'] = 1;
$CFG->forced_plugin_settings['local_rayeshcore']['synthetic_media_hashes'] = $fingerprint;
$CFG->forced_plugin_settings['tool_recyclebin']['coursebinenable'] = 0;

try {
    foreach ([$teacher, $noconfigure, $noadd] as $user) {
        $generator->enrol_user($user->id, $course->id, 'editingteacher');
    }
    $generator->enrol_user($teacher->id, $foreign->id, 'editingteacher');
    $generator->enrol_user($member->id, $course->id, 'student');
    $generator->enrol_user($outsider->id, $course->id, 'student');
    groups_add_member($group->id, $member->id);
    foreach (['configure' => $noconfigure, 'addinstance' => $noadd] as $cap => $user) {
        $role = create_role('Fixture denied ' . $cap, 'deny-' . $cap . '-' . bin2hex(random_bytes(6)), '');
        $roles[] = $role;
        $context = context_course::instance($course->id);
        role_assign($role, $user->id, $context->id);
        assign_capability('mod/rayeshassistant:' . $cap, CAP_PROHIBIT, $role, $context->id);
    }

    $published = static function (int $courseid, string $title) use (
        $DB, $generator, $storage, $admin, $teacher, $wav, $fingerprint
    ): array {
        \core\session\manager::set_user($admin);
        $filename = 'assistant-approved.wav';
        $module = $generator->create_module('resource', ['course' => $courseid, 'defaultfilename' => $filename]);
        $context = context_module::instance($module->cmid);
        $storage->get_file($context->id, 'mod_resource', 'content', 0, '/', $filename)->delete();
        $file = $storage->create_file_from_string([
            'contextid' => $context->id, 'component' => 'mod_resource', 'filearea' => 'content',
            'itemid' => 0, 'filepath' => '/', 'filename' => $filename, 'mimetype' => 'audio/wav', 'sortorder' => 1,
        ], $wav);
        \core\session\manager::set_user($teacher);
        $source = source_registry::register($courseid, $module->cmid, $file->get_id());
        $package = artifact_registry::create_package($courseid, $title);
        $artifact = artifact_registry::create_artifact($courseid, $package->id, 'transcript', $title);
        $candidate = transcript_candidate::revise_segments([
            'kind' => 'transcript_candidate', 'sourceRevisionId' => (int) $source->id,
            'fingerprint' => $fingerprint, 'durationMs' => 1000, 'requestedRange' => ['startMs' => 0, 'endMs' => 1000],
        ], [['startMs' => 0, 'endMs' => 1000, 'text' => 'A reviewed synthetic academic excerpt.', 'language' => 'en']]);
        $initial = artifact_registry::add_revision($courseid, $artifact->id, $candidate, [(int) $source->id]);
        $revision = transcript_editor::save($courseid, $initial->id, [
            'segment0text' => 'An approved academic excerpt.', 'segment0language' => 'en',
        ]);
        release_authorization::approve($courseid, $revision->id, $revision->contenthash, 'transcript');
        $section = $DB->get_field('course_sections', 'id', ['course' => $courseid, 'section' => 1], MUST_EXIST);
        $receipt = transcript_publication::publish($courseid, $revision->id, $title, (int) $section, 0);
        // Simulate the ready local receipt. The separate knowledge fixture proves the actual PostgreSQL write.
        $DB->insert_record(course_knowledge::TABLE, (object) [
            'courseid' => $courseid, 'publicationid' => $receipt->id, 'revisionid' => $revision->id,
            'sourceid' => $source->id, 'fingerprint' => hash('sha256', \local_rayeshcore\transcript_files::render(
                json_decode($revision->payloadjson, true, flags: JSON_THROW_ON_ERROR)
            )['transcript.txt']),
            'processingorigin' => 'd3f00f7f-876b-4bdd-91dc-46d834e4c905', 'state' => 'ready', 'timemodified' => time(),
        ]);
        return [$receipt, $source];
    };
    [$coursepublished, $original] = $published($course->id, 'Approved assistant source');
    [$othercoursepublished] = $published($foreign->id, 'Foreign assistant source');
    $expectedsource = (int) $coursepublished->id;
    $foreignsource = (int) $othercoursepublished->id;
    $create = static fn(string $name, array $settings = []): stdClass => add_moduleinfo((object) ($settings + [
        'course' => $course->id, 'section' => 1, 'modulename' => 'rayeshassistant', 'module' => $native->id,
        'name' => $name, 'visible' => 1, 'visibleoncoursepage' => 1,
    ]), $course);

    \core\session\manager::set_user($noconfigure);
    $deny(static fn() => rayeshassistant_add_instance((object) ['course' => $course->id, 'name' => 'Denied']), 'nopermissions');
    \core\session\manager::set_user($noadd);
    $deny(static fn() => rayeshassistant_add_instance((object) ['course' => $course->id, 'name' => 'Denied']), 'nopermissions');
    \core\session\manager::set_user($teacher);
    $deny(static fn() => rayeshassistant_add_instance((object) [
        'course' => $course->id, 'name' => 'Foreign selection', 'sourceids' => [$foreignsource],
    ]), 'invalidsources');
    $deny(static fn() => rayeshassistant_add_instance((object) [
        'course' => $course->id, 'name' => 'Invalid retention', 'retentiondays' => 31,
    ]), 'invalidretention');
    $availability = json_encode(\core_availability\tree::get_root_json(
        [\availability_group\condition::get_json($group->id)]
    ), JSON_THROW_ON_ERROR);
    $first = $create('Assistant restricted fixture', ['mode' => 'practice', 'sourceids' => [$expectedsource],
        'retentiondays' => 7, 'availability' => $availability]);
    $second = $create('Assistant open fixture');
    $assert(activity::publication_ids($first->instance) === [$expectedsource] && activity::publication_ids($second->instance) === [],
        'Two native Assistants shared their source selection unexpectedly.');
    $firstinstance = $DB->get_record('rayeshassistant', ['id' => $first->instance], '*', MUST_EXIST);
    $assert($firstinstance->mode === 'practice' && (int) $firstinstance->retentiondays === 7
        && (int) $firstinstance->restrictactivequiz === 1, 'The activity lost its native teaching and privacy settings.');

    $viewer = $login($member, $password);
    $outside = $login($outsider, $password);
    $editor = $login($teacher, $password);
    $deniededitor = $login($noconfigure, $password);
    $deniedadder = $login($noadd, $password);
    $firstview = new moodle_url('/mod/rayeshassistant/view.php', ['id' => $first->coursemodule]);
    $secondview = new moodle_url('/mod/rayeshassistant/view.php', ['id' => $second->coursemodule]);
    $practicelabel = '>' . s(get_string('mode_practice', 'mod_rayeshassistant')) . '</p>';
    $explainlabel = '>' . s(get_string('mode_explain', 'mod_rayeshassistant')) . '</p>';
    $assert(str_contains($http($viewer, $firstview), $practicelabel)
        && !str_contains($http($outside, $firstview), $practicelabel),
        'The grouped native Assistant did not enforce its native group availability.');
    $assert(str_contains($http($outside, $secondview), $explainlabel),
        'The active enrolled learner could not open the independently accessible second instance.');
    $add = new moodle_url('/course/modedit.php', ['add' => 'rayeshassistant', 'course' => $course->id, 'section' => 1]);
    $edit = new moodle_url('/course/modedit.php', ['update' => $first->coursemodule]);
    $form = $http($editor, $add);
    $assert(str_contains($form, 'Approved assistant source') && !str_contains($form, 'Foreign assistant source')
        && str_contains($form, 'Teaching mode'), 'The native add form did not show only approved local sources.');
    $editform = $http($editor, $edit);
    $assert(str_contains($editform, 'Teaching mode') && preg_match('/<option[^>]+value="' . $expectedsource . '"[^>]+selected/i', $editform),
        'The native update form did not select the current exact scope.');
    $assert(!str_contains($http($deniededitor, $edit), 'Teaching and privacy settings')
        && !str_contains($http($deniedadder, $add), 'Teaching and privacy settings')
        && !str_contains($http($viewer, $edit), 'Teaching and privacy settings'),
        'An unauthorized actor opened the native configuration form.');
    $html = new DOMDocument();
    @$html->loadHTML($editform);
    $elements = new DOMXPath($html);
    $params = [];
    foreach ($elements->query('//form[.//select[@name="mode"]]/.//input[@type="hidden"]') as $element) {
        $params[$element->getAttribute('name')] = $element->getAttribute('value');
    }
    $assert(!empty($params['sesskey']), 'The native configuration form did not generate a submission token.');
    curl_setopt_array($editor, [
        CURLOPT_URL => $edit->out(false), CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(array_replace($params, [
            'name' => 'Forged assistant source', 'mode' => 'practice', 'retentiondays' => 7,
            'sourceids' => [$foreignsource], 'submitbutton' => 1, 'availabilityconditionsjson' => $availability,
        ])),
    ]);
    $body = curl_exec($editor);
    $currentname = (string) $DB->get_field('rayeshassistant', 'name', ['id' => $first->instance]);
    $currentscope = activity::publication_ids($first->instance);
    $assert(is_string($body) && str_contains($body, s(get_string('invalidsources', 'mod_rayeshassistant')))
        && $currentname === 'Assistant restricted fixture' && $currentscope === [$expectedsource],
        sprintf('The native form failed to reject the cross-course selection. HTTP %d, name unchanged: %s, scope unchanged: %s.',
            curl_getinfo($editor, CURLINFO_RESPONSE_CODE), $currentname === 'Assistant restricted fixture' ? 'yes' : 'no',
            $currentscope === [$expectedsource] ? 'yes' : 'no'));
    \core\session\manager::set_user($admin);
    set_coursemodule_visible($first->coursemodule, 0);
    $assert(!str_contains($http($viewer, $firstview), $practicelabel),
        'A learner could still see a native hidden Assistant.');
    $manual = $DB->get_record('enrol', ['courseid' => $course->id, 'enrol' => 'manual'], '*', MUST_EXIST);
    enrol_get_plugin('manual')->update_user_enrol($manual, $outsider->id, ENROL_USER_SUSPENDED);
    $assert(!str_contains($http($outside, $secondview), $explainlabel),
        'A learner could still see the Assistant after suspension of the active course enrolment.');

    \core\session\manager::set_user($teacher);
    $update = (object) ['coursemodule' => $second->coursemodule, 'instance' => $second->instance,
        'course' => $course->id, 'name' => 'Updated Assistant', 'mode' => 'practice', 'retentiondays' => 30,
        'sourceids' => [$expectedsource]];
    $assert(rayeshassistant_update_instance($update) && activity::publication_ids($second->instance) === [$expectedsource],
        'Native update did not persist the new teaching scope.');
    source_lifecycle::withdraw($course->id, $original->id);
    $deny(static fn() => rayeshassistant_update_instance($update), 'invalidsources');
    \core\session\manager::set_user($admin);
    course_delete_module($second->coursemodule);
    $assert(!$DB->record_exists('rayeshassistant', ['id' => $second->instance])
        && !activity::publication_ids($second->instance) && activity::publication_ids($first->instance) === [$expectedsource],
        'Deleting one native Assistant removed or retained the wrong data.');
    echo "Native Moodle Assistant configuration verified two distinct instances, active enrolment, group and hidden activity access, current approved scope, and configuration denials.\n";
} finally {
    \core\session\manager::set_user($admin);
    foreach ([$course, $foreign] as $owned) {
        $DB->delete_records(course_knowledge::TABLE, ['courseid' => $owned->id]);
        foreach ($DB->get_records('local_rayeshcore_packages', ['courseid' => $owned->id]) as $package) {
            foreach ($DB->get_records('local_rayeshcore_artifacts', ['packageid' => $package->id]) as $artifact) {
                foreach ($DB->get_records('local_rayeshcore_artifact_revs', ['artifactid' => $artifact->id]) as $revision) {
                    foreach ($DB->get_records('local_rayeshcore_approvals', ['revisionid' => $revision->id]) as $approval) {
                        $DB->delete_records('local_rayeshcore_release_auths', ['approvalid' => $approval->id]);
                    }
                    $DB->delete_records('local_rayeshcore_approvals', ['revisionid' => $revision->id]);
                    $DB->delete_records('local_rayeshcore_publications', ['revisionid' => $revision->id]);
                    $DB->delete_records('local_rayeshcore_source_links', ['revisionid' => $revision->id]);
                }
                $DB->delete_records('local_rayeshcore_artifact_revs', ['artifactid' => $artifact->id]);
            }
            $DB->delete_records('local_rayeshcore_artifacts', ['packageid' => $package->id]);
        }
        $DB->delete_records('local_rayeshcore_packages', ['courseid' => $owned->id]);
        $DB->delete_records('local_rayeshcore_source_revs', ['courseid' => $owned->id]);
        delete_course($owned, false);
    }
    foreach ($roles as $role) {
        delete_role($role);
    }
    foreach ([$teacher, $noconfigure, $noadd, $member, $outsider] as $user) {
        delete_user($user);
    }
}
