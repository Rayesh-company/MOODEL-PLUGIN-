<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use core\lock\lock_config;
use moodle_exception;
use moodle_url;
use stdClass;

/** Publishes a reviewed transcript as a native Moodle File activity. */
final class transcript_publication {
    /** Retire an unchanged hidden File under the shared Artifact lock during a privacy request. */
    public static function retire_for_privacy(int $courseid, stdClass $receipt): string {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->libdir . '/resourcelib.php');
        if ($receipt->status !== 'publishing_hidden' || $receipt->component !== 'mod_resource') {
            return $receipt->status;
        }
        $cm = get_coursemodule_from_id('resource', $receipt->nativecmid, $courseid);
        $resource = $DB->get_record('resource', ['id' => $receipt->nativeinstanceid, 'course' => $courseid]);
        if (!$cm || !$resource || (int) $cm->instance !== (int) $resource->id) {
            return 'privacy_quarantined';
        }
        if ($cm->visible || $DB->record_exists('course_modules_completion', ['coursemoduleid' => $cm->id])) {
            return 'privacy_preserved';
        }
        $context = \context_module::instance($cm->id);
        $bytes = [];
        foreach (get_file_storage()->get_area_files($context->id, 'mod_resource', 'content', 0, 'filename ASC', false) as $file) {
            if (!self::matches_file_presentation($file) || $file->get_filesize() > 262144) {
                return 'privacy_quarantined';
            }
            $bytes[$file->get_filename()] = $file->get_content();
        }
        if ($cm->deletioninprogress || !self::matches_resource_presentation($resource)
                || !$receipt->nativehash || !hash_equals($receipt->nativehash, self::snapshot($resource->intro, $bytes))
                || (class_exists(\tool_recyclebin\course_bin::class) && \tool_recyclebin\course_bin::is_enabled())) {
            return 'privacy_quarantined';
        }
        \core_courseformat\formatactions::cm($courseid)->delete((int) $cm->id);
        return $DB->record_exists('course_modules', ['id' => $cm->id]) ? 'privacy_quarantined' : 'privacy_erased';
    }

    /** Require the release capability and native File publishing rights in the destination course. */
    public static function require_release(int $courseid): \context_course {
        $context = studio_access::require_course($courseid);
        foreach (['local/rayeshcore:release', 'moodle/course:manageactivities', 'mod/resource:addinstance',
                'moodle/course:activityvisibility'] as $capability) {
            require_capability($capability, $context);
        }
        return $context;
    }

    /**
     * Create, verify and optionally activate the exact revision in its approved destination.
     *
     * @param int $courseid destination course
     * @param int $revisionid exact reviewed Artifact Revision
     * @param string $title native resource title
     * @param int $sectionid native destination section ID
     * @param int $groupid optional native group audience
     * @param bool $activate whether to show the staged resource
     * @return stdClass durable native publication receipt
     */
    public static function publish(
        int $courseid,
        int $revisionid,
        string $title,
        int $sectionid,
        int $groupid,
        bool $activate = true,
        string $format = 'timestamped',
    ): stdClass {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->libdir . '/resourcelib.php');
        self::require_release($courseid);
        if (!in_array($format, ['plain', 'text', 'timestamped'], true)) {
            throw new moodle_exception('releasedestination', 'local_rayeshcore');
        }
        $revision = artifact_registry::get_revision($courseid, $revisionid);
        $lock = lock_config::get_lock_factory('local_rayeshcore_artifacts')->get_lock((string) $revision->artifactid, 10);
        if (!$lock) {
            throw new moodle_exception('artifactbusy', 'local_rayeshcore');
        }
        try {
            $release = release_authorization::approved_transcript($courseid, $revisionid);
            return source_lifecycle::with_lock($release['draft']['sourceRevisionId'], static function () use (
                $DB, $courseid, $revisionid, $title, $sectionid, $groupid, $activate, $format
            ): stdClass {
                self::require_release($courseid);
                $release = release_authorization::approved_transcript($courseid, $revisionid);
                $destination = self::destination($courseid, $title, $sectionid, $groupid);
                if ($format !== 'timestamped') {
                    $destination['format'] = $format;
                }
                $key = self::authorization_key($release, $destination);
                $receipt = $DB->get_record('local_rayeshcore_publications', ['receiptkey' => $key]);
                $rendered = transcript_files::render($release['draft'], $format);
                $textfiles = [transcript_files::TEXT => $rendered[transcript_files::TEXT]];
                $files = $format === 'text' ? $textfiles : $rendered;
                if (!$receipt && !empty($release['draft']['localmedia']) && $DB->record_exists_sql(
                    "SELECT 1 FROM {local_rayeshcore_publications} p
                       JOIN {local_rayeshcore_artifact_revs} r ON r.id = p.revisionid
                      WHERE r.artifactid = ? AND p.component = 'mod_resource'
                        AND p.status IN ('published', 'publishing_hidden')",
                    [$release['revision']->artifactid]
                )) {
                    throw new moodle_exception('transcriptalreadyreleased', 'local_rayeshcore');
                }
                if (!$receipt) {
                    $receipt = self::stage($courseid, $release, $destination, $files, $key);
                } else {
                    // Retry existing releases with the exact file set recorded at staging.
                    $intro = $DB->get_field('resource', 'intro', ['id' => $receipt->nativeinstanceid, 'course' => $courseid]);
                    if (is_string($intro) && $receipt->nativehash
                            && !hash_equals($receipt->nativehash, self::snapshot($intro, $files))) {
                        // Accept an existing receipt only if it matches one of the approved file layouts.
                        foreach ([$textfiles, $rendered] as $priorfiles) {
                            if (hash_equals($receipt->nativehash, self::snapshot($intro, $priorfiles))) {
                                $files = $priorfiles;
                                break;
                            }
                        }
                    }
                }
                if ((int) $receipt->revisionid !== $revisionid || $receipt->component !== 'mod_resource'
                        || (int) $receipt->approvalid !== (int) $release['approval']->id) {
                    throw new moodle_exception('transcriptpublicationinvalid', 'local_rayeshcore');
                }
                if ($activate && $receipt->status !== 'published') {
                    self::require_release($courseid);
                    release_authorization::approved_transcript($courseid, $revisionid);
                    self::activate($courseid, $receipt, self::destination($courseid, $title, $sectionid, $groupid), $files);
                } else if ($receipt->status === 'published') {
                    self::verify_resource($courseid, $receipt, $destination, $files, true);
                }
                return $receipt;
            });
        } finally {
            $lock->release();
        }
    }

    /** Validate and normalize the native destination and optional group rule. */
    private static function destination(int $courseid, string $title, int $sectionid, int $groupid): array {
        global $CFG;

        $title = trim($title);
        $course = get_course($courseid);
        $section = get_fast_modinfo($course)->get_section_info_by_id($sectionid);
        if ($title === '' || !mb_check_encoding($title, 'UTF-8') || \core_text::strlen($title) > 255
                || preg_match('/[\x00-\x1f\x7f]/', $title) || !$section || !course_visibility::section_is_open($section)
                || !course_allowed_module($course, 'resource') || $groupid < 0 || !groups_group_visible($groupid, $course)) {
            throw new moodle_exception('releasedestination', 'local_rayeshcore');
        }
        $availability = null;
        if ($groupid > 0) {
            $group = groups_get_group($groupid, 'id, courseid');
            if (!$group || (int) $group->courseid !== $courseid || empty($CFG->enableavailability)
                    || !isset(\core_plugin_manager::instance()->get_enabled_plugins('availability')['group'])) {
                throw new moodle_exception('releasedestination', 'local_rayeshcore');
            }
            $availability = json_encode(\core_availability\tree::get_root_json(
                [\availability_group\condition::get_json($groupid)]
            ), JSON_THROW_ON_ERROR);
        }
        return ['title' => $title, 'sectionid' => $sectionid, 'sectionnum' => (int) $section->section,
            'groupid' => $groupid, 'availability' => $availability];
    }

    /** Persist the independent releaser and canonical intent; deduplicate equivalent releases between actors. */
    private static function authorization_key(array $release, array $destination): string {
        global $DB, $USER;

        $settings = ['type' => 'transcript'] + array_intersect_key($destination, array_flip(['title', 'sectionid', 'groupid', 'format']));
        $encoded = json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $hash = hash('sha256', $encoded);
        $approval = (int) $release['approval']->id;
        $key = hash('sha256', "transcript:$approval:$USER->id:$hash");
        if (!$DB->record_exists('local_rayeshcore_release_auths', ['authorizationkey' => $key])) {
            $DB->insert_record('local_rayeshcore_release_auths', (object) [
                'approvalid' => $approval, 'authorizedby' => $USER->id, 'settingsjson' => $encoded,
                'settingshash' => $hash, 'authorizationkey' => $key, 'timecreated' => time(),
            ]);
        }
        return self::receipt_key($approval, $hash);
    }

    /** Identify which native transcript receipt belongs to these exact authorized settings. */
    public static function receipt_key(int $approvalid, string $settingshash): string {
        return hash('sha256', "transcript:$approvalid:$settingshash");
    }

    /** Create the native File with the reviewed text while Moodle withholds the activity. */
    private static function stage(int $courseid, array $release, array $destination, array $files, string $key): stdClass {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            $course = get_course($courseid);
            $module = add_moduleinfo((object) [
                'modulename' => 'resource', 'module' => $DB->get_field('modules', 'id', ['name' => 'resource'], MUST_EXIST),
                'section' => $destination['sectionnum'], 'name' => $destination['title'], 'visible' => 0,
                'visibleoncoursepage' => 1, 'showdescription' => 0, 'availability' => $destination['availability'],
                'display' => RESOURCELIB_DISPLAY_EMBED, 'printintro' => 1, 'filterfiles' => 0, 'files' => 0, 'revision' => 1,
                'introeditor' => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0],
            ], $course);
            $context = \context_module::instance($module->coursemodule);
            $storage = get_file_storage();
            foreach ($files as $filename => $content) {
                $storage->create_file_from_string([
                    'contextid' => $context->id, 'component' => 'mod_resource', 'filearea' => 'content',
                    'itemid' => 0, 'filepath' => '/', 'filename' => $filename,
                    'mimetype' => $filename === transcript_files::TEXT ? 'text/plain' : 'text/vtt',
                    'sortorder' => $filename === transcript_files::TEXT ? 1 : 0,
                ], $content);
            }
            $intro = isset($files[transcript_files::CAPTIONS]) ? self::caption_intro($context->id, 1) : '';
            $DB->set_field('resource', 'intro', $intro, ['id' => $module->instance]);
            $receipt = (object) [
                'revisionid' => $release['revision']->id, 'approvalid' => $release['approval']->id, 'receiptkey' => $key,
                'component' => 'mod_resource', 'nativecmid' => $module->coursemodule, 'nativeinstanceid' => $module->instance,
                'nativehash' => self::snapshot('', $files), 'status' => 'publishing_hidden',
                'timecreated' => time(), 'timemodified' => time(),
            ];
            self::verify_resource($courseid, $receipt, $destination, $files, false);
            $receipt->id = $DB->insert_record('local_rayeshcore_publications', $receipt);
            $transaction->allow_commit();
            return $receipt;
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        }
    }

    /** Verify native activity settings and the expected file set. */
    private static function verify_resource(int $courseid, stdClass $receipt, array $destination, array $files, bool $visible): void {
        global $DB;

        $cm = get_coursemodule_from_id('resource', $receipt->nativecmid, $courseid);
        $resource = $DB->get_record('resource', ['id' => $receipt->nativeinstanceid, 'course' => $courseid]);
        if (!$cm || !$resource || $cm->deletioninprogress || (int) $cm->instance !== (int) $resource->id
                || (bool) $cm->visible !== $visible || !$cm->visibleoncoursepage || $cm->showdescription
                || (int) $cm->section !== $destination['sectionid'] || $cm->availability !== $destination['availability']
                || $resource->name !== $destination['title'] || !self::matches_resource_presentation($resource) || !$receipt->nativehash
                || !hash_equals($receipt->nativehash, self::snapshot($resource->intro, $files))) {
            throw new moodle_exception('transcriptpublicationinvalid', 'local_rayeshcore');
        }
        $context = \context_module::instance($cm->id);
        $stored = get_file_storage()->get_area_files($context->id, 'mod_resource', 'content', 0, 'sortorder DESC', false);
        if (count($stored) !== count($files) || reset($stored)->get_filename() !== transcript_files::TEXT) {
            throw new moodle_exception('transcriptpublicationinvalid', 'local_rayeshcore');
        }
        foreach ($stored as $file) {
            if (!self::matches_file_presentation($file) || !isset($files[$file->get_filename()])
                    || $file->get_content() !== $files[$file->get_filename()]) {
                throw new moodle_exception('transcriptpublicationinvalid', 'local_rayeshcore');
            }
        }
    }

    /** Verify the native File presentation settings. */
    private static function matches_resource_presentation(stdClass $resource): bool {
        return (int) $resource->display === RESOURCELIB_DISPLAY_EMBED && (int) $resource->introformat === (int) FORMAT_HTML
            && (int) $resource->revision === 1 && (int) $resource->filterfiles === 0
            && $resource->displayoptions === serialize(['printintro' => 1]);
    }

    /** Check the format of the transcript and any legacy captions file. */
    private static function matches_file_presentation(\stored_file $file): bool {
        if ($file->is_external_file() || $file->get_filepath() !== '/') {
            return false;
        }
        return match ($file->get_filename()) {
            transcript_files::TEXT => $file->get_mimetype() === 'text/plain' && (int) $file->get_sortorder() === 1,
            transcript_files::CAPTIONS => $file->get_mimetype() === 'text/vtt' && (int) $file->get_sortorder() === 0,
            default => false,
        };
    }

    /** Render a caption link scoped to the exact native File and cache revision. */
    public static function caption_intro(int $contextid, int $revision): string {
        if (!get_file_storage()->file_exists($contextid, 'mod_resource', 'content', 0, '/', transcript_files::CAPTIONS)) {
            return '';
        }
        $captionurl = moodle_url::make_pluginfile_url($contextid, 'mod_resource', 'content', $revision, '/',
            transcript_files::CAPTIONS, true);
        return \html_writer::tag('p', \html_writer::link($captionurl, get_string('transcriptcaptions', 'local_rayeshcore')));
    }

    /**
     * Verify the published native presentation and exact file set before serving dependent evidence.
     * Callers separately authorize their course, actor and publication audience.
     */
    public static function matches_published_files(\cm_info $cm, string $nativehash, string|array $expectedtext): bool {
        global $CFG, $DB;

        require_once($CFG->libdir . '/resourcelib.php');
        $resource = $DB->get_record('resource', ['id' => $cm->instance, 'course' => $cm->course]);
        if (!$resource || $cm->showdescription || !self::matches_resource_presentation($resource)) {
            return false;
        }
        $files = self::read_portable_files($cm->context->id);
        return $files !== null && in_array($files[transcript_files::TEXT], (array) $expectedtext, true)
            && hash_equals($nativehash, self::snapshot($resource->intro, $files));
    }

    /** Return a portable fingerprint of the native text file, including captions for legacy releases. */
    public static function portable_fingerprint(int $contextid, string $intro = '', ?string $nativehash = null,
            ?string $expected = null): ?string {
        $bytes = self::read_portable_files($contextid);
        if ($bytes === null || ($nativehash !== null && !hash_equals($nativehash, self::snapshot($intro, $bytes)))) {
            return null;
        }
        $text = hash('sha256', $bytes[transcript_files::TEXT]);
        if ($expected !== null && !isset($bytes[transcript_files::CAPTIONS])) {
            $legacy = hash('sha256', 'transcript.txt:' . $text);
            if (hash_equals($expected, $legacy)) {
                return $legacy;
            }
        }
        return hash('sha256', $text . hash('sha256', $bytes[transcript_files::CAPTIONS] ?? ''));
    }

    /** Check for a verified file layout with legacy captions. */
    public static function has_legacy_caption_pair(int $contextid): bool {
        return isset(self::read_portable_files($contextid)[transcript_files::CAPTIONS]);
    }

    /** Read the text file and any legacy captions from the native Moodle File area. */
    private static function read_portable_files(int $contextid): ?array {
        $files = get_file_storage()->get_area_files($contextid, 'mod_resource', 'content', 0, 'sortorder DESC', false);
        $bytes = [];
        foreach ($files as $file) {
            if (!self::matches_file_presentation($file) || $file->get_filesize() > 262144) {
                return null;
            }
            $bytes[$file->get_filename()] = $file->get_content();
        }
        return isset($bytes[transcript_files::TEXT]) ? $bytes : null;
    }

    /** @return string Stable fingerprint of the exact approved content and native introduction. */
    private static function snapshot(string $intro, array $files): string {
        ksort($files);
        return hash('sha256', json_encode([$intro, $files], JSON_THROW_ON_ERROR));
    }

    /** Show the complete native File and persist the receipt together. */
    private static function activate(int $courseid, stdClass $receipt, array $destination, array $files): void {
        global $DB;

        $transaction = $DB->start_delegated_transaction();
        try {
            if ($receipt->status !== 'publishing_hidden') {
                throw new moodle_exception('transcriptpublicationinvalid', 'local_rayeshcore');
            }
            self::verify_resource($courseid, $receipt, $destination, $files, false);
            if (!set_coursemodule_visible($receipt->nativecmid, 1, rebuildcache: false)) {
                throw new moodle_exception('transcriptpublicationinvalid', 'local_rayeshcore');
            }
            self::verify_resource($courseid, $receipt, $destination, $files, true);
            $receipt->status = 'published';
            $receipt->timemodified = time();
            $DB->update_record('local_rayeshcore_publications', $receipt);
            rebuild_course_cache($courseid, true);
            $transaction->allow_commit();
        } catch (\Throwable $exception) {
            $transaction->rollback($exception);
        }
    }
}
