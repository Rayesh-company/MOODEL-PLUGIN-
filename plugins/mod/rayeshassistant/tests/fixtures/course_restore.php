<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\artifact_registry;
use local_rayeshcore\course_knowledge;
use local_rayeshcore\release_authorization;
use local_rayeshcore\restore_links;
use local_rayeshcore\source_lifecycle;
use local_rayeshcore\source_registry;
use local_rayeshcore\transcript_candidate;
use local_rayeshcore\transcript_editor;
use local_rayeshcore\transcript_files;
use local_rayeshcore\transcript_publication;
use mod_rayeshassistant\activity;
use mod_rayeshassistant\citation_link;
use mod_rayeshassistant\conversation_history;
use mod_rayeshassistant\restore_scope;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/modlib.php');
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

if (!in_array($CFG->wwwroot, ['http://127.0.0.1:8093', 'http://127.0.0.1:8094'], true) || $SITE->shortname !== 'rayesh-p0-001'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    throw new RuntimeException('Run this fixture only in the isolated Moodle environment.');
}

$assert = static function (bool $valid, string $message): void {
    if (!$valid) {
        throw new RuntimeException($message);
    }
};
$generator = \core\test\testing_util::get_data_generator();
$admin = get_admin();
\core\session\manager::set_user($admin);
$course = $generator->create_course(['shortname' => 'assistant-original-' . bin2hex(random_bytes(6))]);
$teacher = $generator->create_user();
$password = bin2hex(random_bytes(18)) . 'Aa9!';
$learner = $generator->create_user(['password' => $password]);
$group = $generator->create_group(['courseid' => $course->id]);
$storage = get_file_storage();
$waveformat = 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16) . 'data' . pack('V', 32000);
$wav = 'RIFF' . pack('V', strlen($waveformat) + 32000) . $waveformat . str_repeat("\x00", 32000);
$fingerprint = hash('sha256', $wav);
$CFG->forced_plugin_settings['local_rayeshcore']['synthetic_media_enabled'] = 1;
$CFG->forced_plugin_settings['local_rayeshcore']['synthetic_media_hashes'] = $fingerprint;
$CFG->forced_plugin_settings['tool_recyclebin']['coursebinenable'] = 0;
$endpoint = getenv('RAYESH_FIXTURE_PROCESSING_URL');
$token = getenv('RAYESH_FIXTURE_PROCESSING_SECRET');
$verifyindex = $token && $endpoint === 'https://host.docker.internal:18446';
if ($verifyindex) {
    $host = gethostbyname('host.docker.internal');
    $assert((bool) filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4), 'The isolated processing test bridge did not resolve.');
    $octets = explode('.', $host);
    $cidr = $octets[0] . '.' . $octets[1] . '.0.0/16';
    $CFG->curlsecurityblockedhosts = implode("\n", array_diff(explode("\n", $CFG->curlsecurityblockedhosts ?? ''), [$cidr]));
    $CFG->curlsecurityallowedport .= "\n18446";
    $CFG->forced_plugin_settings['local_rayeshcore']['processing_endpoint'] = $endpoint;
    $CFG->forced_plugin_settings['local_rayeshcore']['processing_secret'] = $token;
}
$destinations = [];
$destinationindex = null;

try {
    $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
    $generator->enrol_user($learner->id, $course->id, 'student');
    groups_add_member($group->id, $teacher->id);
    groups_add_member($group->id, $learner->id);
    $makefile = static function (string $title, string $filename) use ($generator, $storage, $admin, $teacher, $course, $wav): stdClass {
        \core\session\manager::set_user($admin);
        $module = $generator->create_module('resource', ['course' => $course->id, 'name' => $title, 'defaultfilename' => $filename]);
        $context = context_module::instance($module->cmid);
        $storage->get_file($context->id, 'mod_resource', 'content', 0, '/', $filename)->delete();
        $file = $storage->create_file_from_string([
            'contextid' => $context->id, 'component' => 'mod_resource', 'filearea' => 'content',
            'itemid' => 0, 'filepath' => '/', 'filename' => $filename, 'mimetype' => 'audio/wav', 'sortorder' => 1,
        ], $wav);
        \core\session\manager::set_user($teacher);
        return source_registry::register($course->id, $module->cmid, $file->get_id());
    };
    $source = $makefile('Original lecture', 'lecture.wav');
    $restrictedsource = $makefile('Restricted original lecture', 'restricted.wav');
    $restrictedavailability = \core_availability\tree::get_root_json([\availability_group\condition::get_json($group->id)],
        \core_availability\tree::OP_AND, false);
    $DB->set_field('course_modules', 'availability', json_encode($restrictedavailability), ['id' => $restrictedsource->cmid]);
    rebuild_course_cache($course->id, true);
    $withdrawn = $makefile('Withdrawn lecture', 'withdrawn.wav');
    source_lifecycle::withdraw($course->id, $withdrawn->id, 'Synthetic fixture withdrawal');
    $title = 'Approved group transcript';
    $package = artifact_registry::create_package($course->id, $title);
    $artifact = artifact_registry::create_artifact($course->id, $package->id, 'transcript', $title);
    $makecaption = static function (int $courseid, int $artifactid, stdClass $origin) use ($fingerprint): stdClass {
        $candidate = transcript_candidate::revise_segments([
            'kind' => 'transcript_candidate', 'sourceRevisionId' => (int) $origin->id,
            'fingerprint' => $fingerprint, 'durationMs' => 1000, 'requestedRange' => ['startMs' => 0, 'endMs' => 1000],
        ], [['startMs' => 0, 'endMs' => 1000, 'text' => 'Synthetic review of thermodynamics.', 'language' => 'en']]);
        $initial = artifact_registry::add_revision($courseid, $artifactid, $candidate, [(int) $origin->id]);
        $revision = transcript_editor::save($courseid, $initial->id, [
            'segment0text' => 'Synthetic thermodynamics and energy transfer.', 'segment0language' => 'en',
        ]);
        release_authorization::approve($courseid, $revision->id, $revision->contenthash, 'transcript');
        return $revision;
    };
    $reviewed = $makecaption($course->id, $artifact->id, $source);
    $sectionid = $DB->get_field('course_sections', 'id', ['course' => $course->id, 'section' => 1], MUST_EXIST);
    $release = transcript_publication::publish($course->id, $reviewed->id, $title, $sectionid, $group->id);
    $origincontext = context_module::instance($release->nativecmid);
    $bytes = transcript_files::render(json_decode($reviewed->payloadjson, true, flags: JSON_THROW_ON_ERROR));
    $DB->insert_record(course_knowledge::TABLE, (object) [
        'courseid' => $course->id, 'publicationid' => $release->id, 'revisionid' => $reviewed->id,
        'sourceid' => $source->id, 'fingerprint' => hash('sha256', $bytes[transcript_files::TEXT]),
        'processingorigin' => 'd3f00f7f-876b-4bdd-91dc-46d834e4c905', 'state' => 'ready', 'timemodified' => time(),
    ]);
    $native = $DB->get_field('modules', 'id', ['name' => 'rayeshassistant'], MUST_EXIST);
    $assistant = add_moduleinfo((object) [
        'course' => $course->id, 'section' => 1, 'modulename' => 'rayeshassistant', 'module' => $native,
        'name' => 'Synthetic engineering Assistant', 'visible' => 1, 'visibleoncoursepage' => 1, 'retentiondays' => 7,
        'mode' => 'practice', 'sourceids' => [(int) $release->id],
    ], $course);
    $turnid = $DB->insert_record(conversation_history::TABLE, (object) [
        'assistantid' => $assistant->instance, 'userid' => $learner->id, 'question' => 'Private synthetic question',
        'status' => 'abstain', 'mode' => 'practice', 'citationsjson' => '[]', 'timecreated' => time(),
    ]);
    \core\session\manager::set_user($admin);
    foreach (['complete', 'omitted', 'marked-captions', 'legacy', 'legacy-without-link', 'legacy-without-captions'] as $variant) {
        $omittranscript = $variant === 'omitted';
        $legacy = str_starts_with($variant, 'legacy');
        $hascaptions = $legacy || $variant === 'marked-captions';
        if ($variant === 'marked-captions') {
            $intro = transcript_publication::caption_intro($origincontext->id, 1);
            $storage->create_file_from_string([
                'contextid' => $origincontext->id, 'component' => 'mod_resource', 'filearea' => 'content',
                'itemid' => 0, 'filepath' => '/', 'filename' => transcript_files::CAPTIONS, 'mimetype' => 'text/vtt', 'sortorder' => 0,
            ], $bytes[transcript_files::CAPTIONS]);
            $DB->set_field('resource', 'intro', $intro, ['id' => $release->nativeinstanceid]);
            ksort($bytes);
            $DB->set_field('local_rayeshcore_publications', 'nativehash',
                hash('sha256', json_encode([$intro, $bytes], JSON_THROW_ON_ERROR)), ['id' => $release->id]);
        }
        $backup = new backup_controller(backup::TYPE_1COURSE, $course->id, backup::FORMAT_MOODLE, backup::INTERACTIVE_YES,
            backup::MODE_GENERAL, $admin->id);
        try {
            $backup->get_plan()->get_setting('users')->set_value(true);
            $backup->get_plan()->get_setting('groups')->set_value(false);
            if ($omittranscript) {
                $backup->get_plan()->get_setting('resource_' . $release->nativecmid . '_included')->set_value(false);
            }
            $backup->finish_ui();
            $backup->execute_plan();
            $stored = $backup->get_results()['backup_destination'];
            $archive = make_request_directory() . '/assistant-course.mbz';
            try {
                $assert($stored->copy_content_to($archive), 'Moodle did not create an archive.');
            } finally {
                $stored->delete();
            }
        } finally {
            $backup->destroy();
        }

        $copy = $generator->create_course(['shortname' => 'assistant-copy-' . bin2hex(random_bytes(6))]);
        $destinations[] = $copy;
        $directory = restore_controller::get_tempdir_name(SITEID, $admin->id);
        $path = make_backup_temp_directory($directory);
        $restore = null;
        try {
            $packer = get_file_packer('application/vnd.moodle.backup');
            $assert((bool) $packer->extract_to_pathname($archive, $path), 'Moodle could not extract the synthetic archive.');
            if ($legacy) {
                $modulexml = "$path/activities/resource_{$release->nativecmid}/module.xml";
                $file = new DOMDocument();
                $assert($file->load($modulexml), 'The native backup omitted its Resource module document.');
                $transcript = $file->getElementsByTagName('transcript')->item(0);
                $assert($transcript !== null, 'The fixture could not locate the descriptor absent from older archives.');
                $transcript->parentNode->removeChild($transcript);
                $file->save($modulexml);
                $resourcexml = dirname($modulexml) . '/resource.xml';
                $assert($file->load($resourcexml), 'The native backup omitted its Resource content document.');
                $intro = $file->getElementsByTagName('intro')->item(0);
                $assert($intro !== null, 'The fixture could not locate the old Resource description.');
                $intro->textContent = '<p>Additional editorial introduction.</p>'
                    . ($variant === 'legacy-without-link' ? '' : $intro->textContent);
                $file->save($resourcexml);
                if ($variant === 'legacy-without-captions') {
                    $filexml = "$path/files.xml";
                    $assert($file->load($filexml), 'The native backup omitted its File manifest.');
                    $caption = (new DOMXPath($file))->query("//file[contextid={$origincontext->id} and filename='captions.vtt']")
                        ->item(0);
                    $assert($caption !== null, 'The fixture could not locate the native caption File.');
                    $caption->parentNode->removeChild($caption);
                    $file->save($filexml);
                }
            }
            $restore = new restore_controller($directory, $copy->id, backup::INTERACTIVE_NO, backup::MODE_GENERAL, $admin->id,
                backup::TARGET_NEW_COURSE);
            $restore->execute_precheck();
            $assert(empty($restore->get_precheck_results()['errors']), 'Moodle rejected native prechecks for the Assistant restore.');
            $restore->execute_plan();
        } finally {
            $restore?->destroy();
            fulldelete($path);
        }

        $instance = $DB->get_record('rayeshassistant', ['course' => $copy->id], '*', MUST_EXIST);
        $assert((int) $instance->id !== (int) $assistant->instance && $instance->mode === 'practice'
            && (int) $instance->retentiondays === 7 && (bool) $instance->restrictactivequiz,
            'The restore confused native identity or teaching settings.');
        $assert(!activity::publication_ids((int) $instance->id)
            && !$DB->record_exists(conversation_history::TABLE, ['assistantid' => $instance->id])
            && $DB->record_exists(conversation_history::TABLE, ['id' => $turnid])
            && !$DB->record_exists(course_knowledge::TABLE, ['courseid' => $copy->id]),
            'Original Assistant scope, learner data or index authority survived the copy.');
        $candidate = $DB->get_record(restore_scope::TABLE, ['assistantid' => $instance->id, 'ordinal' => 1], '*', MUST_EXIST);
        $records = $DB->get_records('local_rayeshcore_restore_links', ['courseid' => $copy->id]);
        $tombstones = array_filter($records, static fn(stdClass $record): bool => $record->status === 'withdrawn');
        $assert(count($tombstones) === 1 && reset($tombstones)->cmid && (int) reset($tombstones)->cmid !== (int) $withdrawn->cmid,
            'A withdrawn source lost its destination tombstone.');
        $restrictedcopy = $DB->get_record('resource', ['name' => 'Restricted original lecture', 'course' => $copy->id], 'id', MUST_EXIST);
        $restrictedcm = get_coursemodule_from_instance('resource', $restrictedcopy->id, $copy->id, false, MUST_EXIST);
        $assert(!$restrictedcm->visible && !$restrictedcm->visibleold,
            'A registered restricted original became visible after restoring without groups.');
        if ($omittranscript) {
            $assert($candidate->sourcecmid === null, 'An omitted activity did not remain unresolved.');
            continue;
        }
        $mapped = $DB->get_record('local_rayeshcore_restore_links', ['courseid' => $copy->id, 'kind' => 'transcript']);
        $expectedstatus = $legacy ? 'unresolved' : 'pending';
        $assert($mapped && $mapped->status === $expectedstatus && (int) $mapped->cmid === (int) $candidate->sourcecmid
            && (int) $mapped->cmid !== (int) $release->nativecmid, "Native transcript references were not remapped for $variant.");
        $cm = get_coursemodule_from_id('resource', $mapped->cmid, $copy->id, false, MUST_EXIST);
        $resource = $DB->get_record('resource', ['id' => $cm->instance, 'course' => $copy->id], '*', MUST_EXIST);
        $copycontext = context_module::instance($cm->id);
        $intro = $variant === 'marked-captions' ? transcript_publication::caption_intro($copycontext->id, (int) $resource->revision) : '';
        $assert(!$cm->visible && !$cm->visibleold && $resource->intro === $intro
            && !str_contains($resource->intro, '/' . $origincontext->id . '/mod_resource/content/'),
            'The restored transcript was visible or its caption URL pointed at the original context.');
        foreach ($bytes as $filename => $content) {
            $file = $storage->get_file($copycontext->id, 'mod_resource', 'content', 0, '/', $filename);
            if ($filename === transcript_files::CAPTIONS && (!$hascaptions || $variant === 'legacy-without-captions')) {
                $assert(!$file, 'The restored text-only File unexpectedly included a caption.');
            } else {
                $assert($file && $file->get_content() === $content,
                    'Restored transcript or captions differ from the approved native bytes.');
            }
        }
        $generator->enrol_user($learner->id, $copy->id, 'student');
        $assert(!get_fast_modinfo($copy->id, $learner->id)->get_cm($cm->id)->uservisible,
            'An enrolled learner could see the staged group transcript after restoring without groups.');

        if ($variant === 'complete') {
            $generator->enrol_user($teacher->id, $copy->id, 'editingteacher');
            \core\session\manager::set_user($learner);
            $unavailable = course_knowledge::search($copy->id, 'thermodynamics');
            $assert(($unavailable['status'] ?? '') === 'index_unavailable' && !$unavailable['hits'],
                'The restored learner could retrieve an original source before destination authority.');
            \core\session\manager::set_user($teacher);
            $mappedsource = $DB->get_record('local_rayeshcore_restore_links', [
                'courseid' => $copy->id, 'kind' => 'source', 'status' => 'pending',
                'pathhash' => hash('sha256', json_encode(['/', 'lecture.wav'], JSON_THROW_ON_ERROR)),
            ], '*', MUST_EXIST);
            $newsource = restore_links::register_source($copy->id, $mappedsource->id);
            $assert((int) $newsource->id !== (int) $source->id && (int) $newsource->courseid === (int) $copy->id,
                'Source re-registration reused original provenance.');
            $newtitle = 'Independently approved destination transcript';
            $newpackage = artifact_registry::create_package($copy->id, $newtitle);
            $newartifact = artifact_registry::create_artifact($copy->id, $newpackage->id, 'transcript', $newtitle);
            $newreview = $makecaption($copy->id, $newartifact->id, $newsource);
            $newsection = $DB->get_field('course_sections', 'id', ['course' => $copy->id, 'section' => 1], MUST_EXIST);
            $newrelease = transcript_publication::publish($copy->id, $newreview->id, $newtitle, $newsection, 0);
            $assert((int) $newrelease->id !== (int) $release->id && (int) $newrelease->nativecmid !== (int) $mapped->cmid,
                'The destination release reused the original receipt or activated the archived copy.');
            $snapshot = course_knowledge::indexable((int) $copy->id, (int) $newrelease->id);
            $assert($snapshot !== null, 'The independently approved transcript did not have a current native receipt.');
            if ($verifyindex) {
                $destinationindex = course_knowledge::index($copy->id, $newrelease->id);
                $assert($destinationindex->state === 'ready' && (int) $destinationindex->sourceid === (int) $newsource->id,
                    'The fresh destination index lacked its own authorized source.');
            } else {
                // This restore check needs the ready receipt, without dispatching a processing request.
                $DB->insert_record(course_knowledge::TABLE, (object) [
                    'courseid' => $copy->id, 'publicationid' => $newrelease->id, 'revisionid' => $newreview->id,
                    'sourceid' => $newsource->id, 'fingerprint' => $snapshot['fingerprint'], 'state' => 'ready',
                    'processingorigin' => 'moodle-local', 'timemodified' => time(),
                ]);
            }
            $cmid = (int) get_coursemodule_from_instance('rayeshassistant', $instance->id, $copy->id, false, MUST_EXIST)->id;
            rayeshassistant_update_instance((object) [
                'course' => $copy->id, 'coursemodule' => $cmid, 'instance' => $instance->id, 'name' => $instance->name,
                'mode' => $instance->mode, 'retentiondays' => $instance->retentiondays, 'sourceids' => [(int) $newrelease->id],
            ]);
            $client = curl_init();
            curl_setopt_array($client, [
                CURLOPT_CONNECT_TO => ['127.0.0.1:8093:127.0.0.1:80'], CURLOPT_COOKIEFILE => '',
                CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
            ]);
            $login = new moodle_url('/login/index.php');
            curl_setopt($client, CURLOPT_URL, $login->out(false));
            $form = curl_exec($client);
            preg_match('/<input[^>]+name="logintoken"[^>]+value="([^"]+)"/i', (string) $form, $parameters);
            $assert(!empty($parameters[1]), 'Native Moodle login did not provide a session token.');
            curl_setopt($client, CURLOPT_POSTFIELDS, http_build_query([
                'username' => $learner->username, 'password' => $password, 'logintoken' => $parameters[1],
            ]));
            curl_setopt($client, CURLOPT_FOLLOWLOCATION, true);
            $home = curl_exec($client);
            $assert(str_contains((string) $home, '/login/logout.php'), 'The destination learner did not sign in.');
            curl_setopt_array($client, [CURLOPT_HTTPGET => true, CURLOPT_FOLLOWLOCATION => false]);
            $passage = $snapshot['segments'][0];
            $viewer = citation_link::url($cmid, $passage + $snapshot);
            $viewer->param('transcript', 1);
            curl_setopt($client, CURLOPT_URL, $viewer->out(false));
            $page = curl_exec($client);
            $assert(curl_getinfo($client, CURLINFO_RESPONSE_CODE) === 200
                && str_contains((string) $page, 'id="transcript-segment-0-1000"')
                && str_contains((string) $page, $passage['text']),
                'The restored Assistant did not open the independently approved destination transcript.');
            $oldviewer = new moodle_url($viewer, [
                'publicationId' => $release->id, 'artifactRevisionId' => $reviewed->id, 'sourceRevisionId' => $source->id,
            ]);
            curl_setopt($client, CURLOPT_URL, $oldviewer->out(false));
            $page = curl_exec($client);
            $assert(curl_getinfo($client, CURLINFO_RESPONSE_CODE) === 404 && !str_contains((string) $page, $passage['text']),
                'The restored Assistant opened the original course transcript using an old receipt.');
            if ($verifyindex) {
                \core\session\manager::set_user($learner);
                $result = course_knowledge::search($copy->id, 'thermodynamics', 6, activity::publication_ids((int) $instance->id));
                $assert(($result['status'] ?? '') === 'ready' && count($result['hits']) === 1
                    && (int) $result['hits'][0]['publicationId'] === (int) $newrelease->id
                    && (int) $result['hits'][0]['cmid'] === (int) $newrelease->nativecmid,
                    'Restored Assistant scope did not retrieve only the freshly authorized destination publication.');
            }
            \core\session\manager::set_user($admin);
        }
    }
    echo "Moodle restored native Assistant settings, hidden text and legacy transcript files, and withdrawn Source mappings.\n";
    if ($verifyindex) {
        echo "The authorized destination release rebuilt a fresh scoped PostgreSQL index.\n";
    }
} finally {
    \core\session\manager::set_user($admin);
    if ($destinationindex) {
        course_knowledge::revoke_snapshot($destinationindex);
    }
    foreach ([$course, ...$destinations] as $owned) {
        delete_course($owned, false);
    }
    delete_user($teacher);
    delete_user($learner);
}
