<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use context_course;
use core\lock\lock_config;
use core_availability\tree;
use core_courseformat\sectiondelegatemodule;
use core_text;
use moodle_exception;
use section_info;
use stdClass;

/** Records exact quiz approvals and independently authorized Moodle destinations. */
final class release_authorization {
    /**
     * Record the reviewer, exact displayed revision hash and approval time.
     *
     * @param int $courseid current course
     * @param int $revisionid exact revision shown to the reviewer
     * @param string $expectedhash hash shown with the review
     * @return stdClass Approval record
     */
    public static function approve(int $courseid, int $revisionid, string $expectedhash, string $kind = 'quiz'): stdClass {
        global $DB, $USER;

        require_capability('local/rayeshcore:approve', studio_access::require_course($courseid));
        return self::with_latest_revision($courseid, $revisionid, static function (stdClass $revision) use ($DB, $USER, $expectedhash, $kind) {
            if (!hash_equals($revision->contenthash, $expectedhash)) {
                throw new moodle_exception('releasechanged', 'local_rayeshcore');
            }
            if ($kind === 'transcript' && (int) $revision->revisionno < 2) {
                throw new moodle_exception('transcriptneedsreview', 'local_rayeshcore');
            }
            $approval = $DB->get_record('local_rayeshcore_approvals', ['revisionid' => $revision->id]);
            if ($approval) {
                self::require_exact_approval($revision, $approval);
                return $approval;
            }
            $approval = (object) [
                'revisionid' => $revision->id,
                'contenthash' => $revision->contenthash,
                'approvedby' => $USER->id,
                'timecreated' => time(),
            ];
            $approval->id = $DB->insert_record('local_rayeshcore_approvals', $approval);
            return $approval;
        }, $kind);
    }

    /**
     * Read the exact Approval if present, with the current source access.
     *
     * @param int $courseid current course
     * @param int $revisionid exact revision shown
     * @return stdClass|null Approval record
     */
    public static function approval_for(int $courseid, int $revisionid, string $kind = 'quiz'): ?stdClass {
        global $DB;

        $context = studio_access::require_course($courseid);
        if (!has_any_capability(['local/rayeshcore:approve', 'local/rayeshcore:release'], $context)) {
            require_capability('local/rayeshcore:approve', $context);
        }
        $revision = self::latest_revision($courseid, $revisionid, $kind);
        $approval = $DB->get_record('local_rayeshcore_approvals', ['revisionid' => $revision->id]);
        if ($approval) {
            self::require_exact_approval($revision, $approval);
        }
        return $approval ?: null;
    }

    /** Return the approved, exact current transcript under the independent release capability. */
    public static function approved_transcript(int $courseid, int $revisionid): array {
        global $DB;

        require_capability('local/rayeshcore:release', studio_access::require_course($courseid));
        $revision = self::latest_revision($courseid, $revisionid, 'transcript');
        if ((int) $revision->revisionno < 2) {
            throw new moodle_exception('transcriptneedsreview', 'local_rayeshcore');
        }
        $approval = self::require_exact_approval($revision, $DB->get_record('local_rayeshcore_approvals', ['revisionid' => $revisionid]));
        return ['approval' => $approval, 'revision' => $revision,
            'draft' => json_decode($revision->payloadjson, true, flags: JSON_THROW_ON_ERROR)];
    }

    /**
     * Bind one approved revision to a typed Moodle destination and distribution policy.
     *
     * @param int $courseid current course
     * @param int $revisionid approved revision to release
     * @param array $settings requested native settings without any quiz content
     * @return stdClass Release Authorization record
     */
    public static function authorize(int $courseid, int $revisionid, array $settings): stdClass {
        global $DB, $USER;

        $context = self::require_release($courseid);
        return self::with_latest_revision($courseid, $revisionid, static function (stdClass $revision) use (
            $DB, $USER, $context, $settings
        ) {
            $approval = self::require_exact_approval(
                $revision,
                $DB->get_record('local_rayeshcore_approvals', ['revisionid' => $revision->id]),
            );
            $destination = self::destination($context, $settings);
            $encoded = json_encode($destination['settings'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $settingshash = hash('sha256', $encoded);
            $key = hash('sha256', $approval->id . ':' . $USER->id . ':' . $settingshash);
            $receipt = $DB->get_record('local_rayeshcore_release_auths', ['authorizationkey' => $key]);
            if ($receipt) {
                return $receipt;
            }
            $receipt = (object) [
                'approvalid' => $approval->id,
                'authorizedby' => $USER->id,
                'settingsjson' => $encoded,
                'settingshash' => $settingshash,
                'authorizationkey' => $key,
                'timecreated' => time(),
            ];
            $receipt->id = $DB->insert_record('local_rayeshcore_release_auths', $receipt);
            return $receipt;
        });
    }

    /**
     * Recheck the exact approval and current Moodle permissions before publication.
     *
     * @param int $courseid current course
     * @param int $authorizationid authorization selected by its authorizing user
     * @return array{authorization:stdClass,revision:stdClass,settings:array,sectionnum:int}
     */
    public static function for_publication(int $courseid, int $authorizationid): array {
        global $DB, $USER;

        $context = self::require_release($courseid);
        $authorization = $DB->get_record('local_rayeshcore_release_auths', [
            'id' => $authorizationid,
            'authorizedby' => $USER->id,
        ]);
        if (!$authorization || !hash_equals($authorization->settingshash, hash('sha256', $authorization->settingsjson))) {
            throw new moodle_exception('releasedestination', 'local_rayeshcore');
        }
        $approval = $DB->get_record('local_rayeshcore_approvals', ['id' => $authorization->approvalid]);
        if (!$approval) {
            throw new moodle_exception('releaseunapproved', 'local_rayeshcore');
        }
        $revision = self::latest_revision($courseid, (int) $approval->revisionid);
        self::require_exact_approval($revision, $approval);
        $settings = json_decode($authorization->settingsjson, true);
        if (!is_array($settings)) {
            throw new moodle_exception('releasedestination', 'local_rayeshcore');
        }
        return [
            'authorization' => $authorization,
            'revision' => $revision,
        ] + self::destination($context, $settings, stored: true);
    }

    /**
     * List destinations the releaser can select in this course.
     *
     * @param int $courseid current course
     * @return array selectable section, bank and audience options
     */
    public static function destination_options(int $courseid): array {
        global $CFG;

        $context = self::require_release($courseid);
        require_once($CFG->libdir . '/questionlib.php');
        $modinfo = get_fast_modinfo($courseid);
        $sections = [];
        foreach ($modinfo->get_section_info_all() as $section) {
            if (self::section_available($section)) {
                $sections[$section->id] = get_section_name($courseid, $section);
            }
        }
        $banks = [];
        foreach ($modinfo->get_instances_of('qbank') as $bank) {
            if (self::bank_available($bank) && question_get_default_category($bank->context->id)) {
                $banks[$bank->id] = format_string($bank->name, true, ['context' => $bank->context]);
            }
        }
        $course = get_course($courseid);
        $audiences = [];
        if (groups_group_visible(0, $course)) {
            $audiences[0] = get_string('releasecourseaudience', 'local_rayeshcore');
        }
        if (self::group_release_available($course)) {
            foreach (groups_get_all_groups($course->id) as $group) {
                if (groups_group_visible($group->id, $course)) {
                    $audiences[$group->id] = format_string($group->name, true, ['context' => $context]);
                }
            }
        }
        return ['sections' => $sections, 'banks' => $banks, 'audiences' => $audiences];
    }

    /**
     * Serialize changes against the Artifact lock used by the revision editor.
     *
     * @param int $courseid current course
     * @param int $revisionid exact revision
     * @param callable $action operation on the current revision
     * @return stdClass Approval or Release Authorization
     */
    private static function with_latest_revision(int $courseid, int $revisionid, callable $action, string $kind = 'quiz'): stdClass {
        $revision = artifact_registry::get_revision($courseid, $revisionid);
        $lock = lock_config::get_lock_factory('local_rayeshcore_artifacts')->get_lock((string) $revision->artifactid, 10);
        if (!$lock) {
            throw new moodle_exception('artifactbusy', 'local_rayeshcore');
        }
        try {
            return $action(self::latest_revision($courseid, $revisionid, $kind));
        } finally {
            $lock->release();
        }
    }

    /**
     * Confirm a releasable current draft and the author's live Source Revision access.
     *
     * @param int $courseid current course
     * @param int $revisionid exact revision
     * @return stdClass immutable Artifact Revision
     */
    private static function latest_revision(int $courseid, int $revisionid, string $kind = 'quiz'): stdClass {
        global $DB;

        $revision = artifact_registry::get_revision($courseid, $revisionid);
        $latest = $DB->get_records(
            'local_rayeshcore_artifact_revs',
            ['artifactid' => $revision->artifactid],
            'revisionno DESC',
            'id',
            0,
            1,
        );
        if ((int) array_key_first($latest) !== $revisionid
                || !hash_equals($revision->contenthash, hash('sha256', $revision->payloadjson . "\n" . $revision->sourcejson))) {
            throw new moodle_exception('releasechanged', 'local_rayeshcore');
        }

        $draft = json_decode($revision->payloadjson, true);
        $sources = json_decode($revision->sourcejson, true);
        if ($revision->provenance === artifact_registry::LEGACY_PROVENANCE || !is_array($sources)
                || $sources !== [$draft['sourceRevisionId'] ?? null] || !is_int($sources[0])) {
            throw new moodle_exception('artifactunavailable', 'local_rayeshcore');
        }
        if ($kind === 'transcript') {
            transcript_editor::read($courseid, $revisionid);
            return $revision;
        }
        if ($kind !== 'quiz' || ($draft['kind'] ?? '') !== 'quiz_draft' || !is_array($draft['questions'] ?? null) || !$draft['questions']) {
            throw new moodle_exception('artifactunavailable', 'local_rayeshcore');
        }
        source_registry::resolve($courseid, $sources[0]);
        return $revision;
    }

    /**
     * Reject a missing or stale approval receipt.
     *
     * @param stdClass $revision exact revision
     * @param stdClass|false $approval saved receipt
     * @return stdClass exact Approval
     */
    private static function require_exact_approval(stdClass $revision, stdClass|false $approval): stdClass {
        if (!$approval || (int) $approval->approvedby <= 0 || (int) $approval->revisionid !== (int) $revision->id
                || !hash_equals($revision->contenthash, $approval->contenthash)) {
            throw new moodle_exception('releaseunapproved', 'local_rayeshcore');
        }
        return $approval;
    }

    /**
     * Check both Rayesh release rights and native Quiz creation/visibility authority.
     *
     * @param int $courseid current course
     * @return context_course authorized context
     */
    private static function require_release(int $courseid): context_course {
        global $CFG;

        require_once($CFG->dirroot . '/course/lib.php');
        $context = studio_access::require_course($courseid);
        foreach (['local/rayeshcore:release', 'moodle/course:manageactivities', 'mod/quiz:addinstance',
                'moodle/course:activityvisibility'] as $capability) {
            require_capability($capability, $context);
        }
        if (!course_allowed_module(get_course($courseid), 'quiz')) {
            throw new moodle_exception('releasedestination', 'local_rayeshcore');
        }
        return $context;
    }

    /**
     * Normalize allowed input and recheck all native destination identifiers.
     *
     * @param context_course $context already authorized course context
     * @param array $settings requested or persistently bound destination
     * @param bool $stored settings loaded from the server-owned receipt
     * @return array{settings:array,sectionnum:int}
     */
    private static function destination(context_course $context, array $settings, bool $stored = false): array {
        global $CFG;

        require_once($CFG->libdir . '/questionlib.php');
        $config = self::normalize_settings($settings, $stored);
        $courseid = (int) $context->instanceid;
        $modinfo = get_fast_modinfo($courseid);
        $section = $modinfo->get_section_info_by_id($config['sectionid']);
        $bank = $modinfo->get_cms()[$config['bankcmid']] ?? null;
        if (!$section || !self::section_available($section) || !$bank || $bank->modname !== 'qbank'
                || $bank->deletioninprogress || !$bank->uservisible) {
            throw new moodle_exception('releasedestination', 'local_rayeshcore');
        }
        require_capability('mod/qbank:view', $bank->context);
        require_capability('moodle/question:add', $bank->context);
        if (!has_any_capability(['moodle/question:usemine', 'moodle/question:useall'], $bank->context)) {
            require_capability('moodle/question:usemine', $bank->context);
        }
        $category = question_get_default_category($bank->context->id);
        if (!$category || ($stored && ($settings['categoryid'] ?? null) !== (int) $category->id)) {
            throw new moodle_exception('releasedestination', 'local_rayeshcore');
        }
        $audience = $config['groupid'];
        $course = get_course($courseid);
        if (!groups_group_visible($audience, $course)) {
            throw new moodle_exception('releasedestination', 'local_rayeshcore');
        }
        if ($audience !== 0) {
            $group = groups_get_group($audience, 'id, courseid');
            if (!self::group_release_available($course) || !$group || (int) $group->courseid !== $courseid) {
                throw new moodle_exception('releasedestination', 'local_rayeshcore');
            }
        }
        $config['categoryid'] = (int) $category->id;
        return ['settings' => $config, 'sectionnum' => (int) $section->section];
    }

    /**
     * Check that the selected section and all containing sections allow the authorized audience.
     *
     * @param section_info $section selected section
     * @return bool
     */
    private static function section_available(section_info $section): bool {
        $seen = [];
        while ($section) {
            if (isset($seen[$section->id]) || !$section->visible || !$section->uservisible || $section->is_orphan()
                    || !self::unrestricted($section->availability)) {
                return false;
            }
            if (!$section->is_delegated()) {
                return true;
            }
            $delegate = $section->get_component_instance();
            if (!$delegate instanceof sectiondelegatemodule || !$delegate->is_enabled()) {
                return false;
            }
            $module = $delegate->get_cm();
            if (!$module->visible || !$module->uservisible || $module->deletioninprogress
                    || !self::unrestricted($module->availability)) {
                return false;
            }
            $seen[$section->id] = true;
            $section = $delegate->get_parent_section();
        }
        return false;
    }

    /**
     * Check that native availability adds no restrictions to the authorized settings.
     *
     * @param string|null $conditions native availability tree serialized as JSON
     * @return bool
     */
    private static function unrestricted(?string $conditions): bool {
        if ($conditions === null || $conditions === '') {
            return true;
        }
        $structure = json_decode($conditions);
        if (($structure->c ?? null) !== []) {
            return false;
        }
        try {
            return (new tree($structure))->is_empty();
        } catch (\coding_exception $exception) {
            return false;
        }
    }

    /**
     * Validate the exact destination settings and grade/feedback policy.
     *
     * @param array $settings requested settings
     * @param bool $stored include the server-owned category identifier
     * @return array canonical settings with consistent field order
     */
    private static function normalize_settings(array $settings, bool $stored): array {
        $fields = ['title', 'sectionid', 'bankcmid', 'purpose', 'groupid', 'timeopen', 'timeclose', 'timelimit', 'attempts',
            'grade', 'feedback'];
        if ($stored) {
            $fields[] = 'categoryid';
        }
        if (array_diff(array_keys($settings), $fields)) {
            throw new moodle_exception('releaseinvalid', 'local_rayeshcore');
        }
        foreach (['sectionid', 'bankcmid', 'groupid', 'timeopen', 'timeclose', 'timelimit', 'attempts'] as $field) {
            if (!is_int($settings[$field] ?? null) || $settings[$field] < 0 || $settings[$field] > 2147483647) {
                throw new moodle_exception('releaseinvalid', 'local_rayeshcore');
            }
        }
        $title = $settings['title'] ?? null;
        $purpose = $settings['purpose'] ?? null;
        $grade = $settings['grade'] ?? null;
        if (!is_string($title) || trim($title) === '' || !mb_check_encoding($title, 'UTF-8')
                || core_text::strlen($title) > 255 || preg_match('/[\x00-\x1f\x7f]/', $title)
                || !in_array($purpose, ['practice', 'graded'], true)
                || (!is_int($grade) && !is_float($grade)) || !is_finite((float) $grade) || $grade < 0 || $grade > 99999.99999
                || ($purpose === 'practice' ? $grade != 0 : $grade <= 0)
                || $settings['attempts'] > 10 || ($settings['timeclose'] && $settings['timeclose'] <= $settings['timeopen'])) {
            throw new moodle_exception('releaseinvalid', 'local_rayeshcore');
        }
        $nativegrade = round((float) $grade, 5);
        if ($nativegrade !== (float) $grade) {
            throw new moodle_exception('releaseinvalid', 'local_rayeshcore');
        }
        $feedback = $settings['feedback'] ?? ($purpose === 'practice' ? 'after_attempt' : 'never');
        $allowedfeedback = $purpose === 'practice' ? ['after_attempt'] : ['never'];
        if ($purpose === 'graded' && $settings['timeclose'] > 0) {
            $allowedfeedback[] = 'after_close';
        }
        if (!in_array($feedback, $allowedfeedback, true)) {
            throw new moodle_exception('releaseinvalid', 'local_rayeshcore');
        }
        return [
            'title' => trim($title),
            'sectionid' => $settings['sectionid'],
            'bankcmid' => $settings['bankcmid'],
            'purpose' => $purpose,
            'groupid' => $settings['groupid'],
            'timeopen' => $settings['timeopen'],
            'timeclose' => $settings['timeclose'],
            'timelimit' => $settings['timelimit'],
            'attempts' => $settings['attempts'],
            'grade' => $nativegrade,
            'feedback' => $feedback,
        ];
    }

    /**
     * Check that a bank is visible and usable by this actor.
     *
     * @param \cm_info $bank candidate Question Bank
     * @return bool
     */
    private static function bank_available(\cm_info $bank): bool {
        return $bank->uservisible && !$bank->deletioninprogress && has_capability('mod/qbank:view', $bank->context)
            && has_capability('moodle/question:add', $bank->context)
            && has_any_capability(['moodle/question:usemine', 'moodle/question:useall'], $bank->context);
    }

    /**
     * Verify the course permits both group restrictions and separate native reports.
     *
     * @param stdClass $course native course record
     * @return bool
     */
    private static function group_release_available(stdClass $course): bool {
        global $CFG;

        return !empty($CFG->enableavailability)
            && (empty($course->groupmodeforce) || (int) $course->groupmode === SEPARATEGROUPS)
            && isset(\core_plugin_manager::instance()->get_enabled_plugins('availability')['group']);
    }
}
