<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_aiquizgen;

/** Stage and release protected outputs as native Moodle Pages or Files. */
final class moodle_plus_exports {
    private const TABLE = 'local_aiquizgen_mpexport';

    /** @param \stdClass $course The authorized Moodle course */
    public function __construct(private readonly \stdClass $course) {
    }

    /** Follow native activity creation permissions for the course. */
    public static function can_stage(int $courseid, string $module): bool {
        $context = \context_course::instance($courseid);
        return has_all_capabilities(['moodle/course:manageactivities', "mod/{$module}:addinstance"], $context);
    }

    /** Existing drafts and published Files retain their original format. */
    public function module(array $output): string {
        $record = $this->receipt($output['id']);
        $cm = $record ? $this->native_activity((int) $record->cmid) : null;
        return $cm->modname ?? (moodle_plus_study::supports($output) ? 'page' : 'resource');
    }

    /** Return writable destination sections and the existing draft or released resource. */
    public function options(int $outputid): array {
        $sections = [];
        foreach (get_fast_modinfo($this->course)->get_section_info_all() as $section) {
            if ($section->uservisible) {
                $sections[] = [
                    'id' => (int) $section->id,
                    'name' => html_to_text(get_section_name($this->course, $section), 0, false),
                    'visible' => (bool) $section->visible,
                ];
            }
        }
        $record = $this->receipt($outputid);
        $cm = $record ? $this->native_activity((int) $record->cmid) : null;
        return ['sections' => $sections, 'activity' => $cm ? $this->describe($record, $cm) : null];
    }

    /** Create an empty, hidden native activity. The protected output remains in the notebook until release. */
    public function stage(string $notebook, int $outputid, int $sectionid, string $name, string $type): array {
        global $DB;

        $lock = $this->lock($outputid);
        if (!$lock) {
            return ['status' => 409];
        }
        try {
            $output = (new moodle_plus_outputs($this->course))->read($notebook, $outputid);
            $section = $this->section($sectionid);
            if (!$output || !$section || !$section->uservisible) {
                return ['status' => 404];
            }
            $record = $this->receipt($outputid);
            $existing = $record ? $this->native_activity((int) $record->cmid) : null;
            if ($type !== $this->module($output)) {
                return ['status' => 409];
            }
            if ($existing) {
                if ((int) $existing->section !== $sectionid || $existing->name !== $name) {
                    return ['status' => 409];
                }
                return ['status' => 200, 'activity' => $this->describe($record, $existing)];
            }
            if (!course_allowed_module($this->course, $type)) {
                return ['status' => 403];
            }
            if ($type === 'page' && !moodle_plus_study::parse($output)) {
                return ['status' => 409];
            }
            [$module] = can_add_moduleinfo($this->course, $type, $section->section);
            $info = (object) [
                'modulename' => $type, 'module' => $module->id,
                'course' => $this->course->id, 'section' => $section->section,
                'name' => $name, 'intro' => '', 'introformat' => FORMAT_HTML,
                'visible' => 0, 'visibleoncoursepage' => 1, 'files' => 0,
                'display' => RESOURCELIB_DISPLAY_DOWNLOAD, 'showdescription' => 0,
                'revision' => 1, 'completion' => COMPLETION_TRACKING_NONE,
            ];
            if ($type === 'page') {
                $info->content = '';
                $info->contentformat = FORMAT_HTML;
                $info->display = RESOURCELIB_DISPLAY_OPEN;
                $info->printintro = 0;
                $info->printlastmodified = 0;
            }
            $transaction = $DB->start_delegated_transaction();
            try {
                $added = add_moduleinfo($info, $this->course);
                $receipt = (object) [
                    'courseid' => $this->course->id, 'outputid' => $outputid,
                    'cmid' => $added->coursemodule, 'sectionid' => $sectionid,
                    'resourcerev' => $DB->get_field($type, 'revision', ['id' => $added->instance], MUST_EXIST),
                    'bodyhash' => hash('sha256', $output['text']), 'timecreated' => time(), 'timereleased' => 0,
                ];
                if ($record) {
                    $receipt->id = $record->id;
                    $DB->update_record(self::TABLE, $receipt);
                } else {
                    $receipt->id = $DB->insert_record(self::TABLE, $receipt);
                }
                $transaction->allow_commit();
            } catch (\Throwable $exception) {
                if (!$transaction->is_disposed()) {
                    $transaction->rollback($exception);
                }
                throw $exception;
            }
            $created = $this->native_activity((int) $receipt->cmid);
            return ['status' => 200, 'activity' => $this->describe($receipt, $created)];
        } finally {
            $lock->release();
        }
    }

    /** Recheck the actor and source revisions, then populate and show the activity together. */
    public function release(string $notebook, int $outputid, string $type, bool $evidence, string $language): array {
        global $DB;

        $lock = $this->lock($outputid);
        if (!$lock) {
            return ['status' => 409];
        }
        try {
            $record = $this->receipt($outputid);
            $output = (new moodle_plus_outputs($this->course))->read($notebook, $outputid);
            $cm = $record ? $this->native_activity((int) $record->cmid) : null;
            if (!$output || !$cm) {
                return ['status' => 404];
            }
            $context = \context_module::instance($cm->id);
            if ($cm->modname !== $type) {
                return ['status' => 409];
            }
            if (!$this->can_release($context) || !course_allowed_module($this->course, $type)) {
                return ['status' => 403];
            }
            if ($record->timereleased) {
                return ['status' => 200, 'activity' => $this->describe($record, $cm)];
            }
            $section = $this->section((int) $record->sectionid);
            if (!$section || !$section->visible || !$section->uservisible || (int) $cm->section !== (int) $record->sectionid
                    || (int) $cm->visible !== 0 || !hash_equals($record->bodyhash, hash('sha256', $output['text']))) {
                return ['status' => 409];
            }
            $resource = $DB->get_record($type, ['id' => $cm->instance, 'course' => $this->course->id]);
            $fs = get_file_storage();
            $study = $type === 'page' ? moodle_plus_study::parse($output) : null;
            if (!$resource || (int) $resource->revision !== (int) $record->resourcerev
                    || ($type === 'page' && ($resource->content !== '' || !$study))
                    || $fs->get_area_files($context->id, 'mod_' . $type, 'content', 0, 'id', false)) {
                return ['status' => 409];
            }
            $transaction = $DB->start_delegated_transaction();
            try {
                $resource->instance = $resource->id;
                $resource->coursemodule = $cm->id;
                if ($type === 'page') {
                    $resource->page = ['text' => moodle_plus_study::html($study, $cm->id, $language, $evidence),
                        'format' => FORMAT_HTML, 'itemid' => 0];
                    $resource->printintro = 0;
                    $resource->printlastmodified = 0;
                    $saved = page_update_instance($resource, null);
                } else {
                    $saved = $this->save_file($resource, $context, $output);
                }
                if (!$saved || !\core_courseformat\formatactions::cm($this->course)->set_visibility($cm->id, 1, 1, false)) {
                    throw new \core\exception\moodle_exception('cannotupdate', 'error');
                }
                $record->timereleased = time();
                $DB->update_record(self::TABLE, $record);
                $transaction->allow_commit();
            } catch (\Throwable $exception) {
                if (!$transaction->is_disposed()) {
                    $transaction->rollback($exception);
                }
                throw $exception;
            }
            rebuild_course_cache($this->course->id, true);
            $cm->visible = 1;
            return ['status' => 200, 'activity' => $this->describe($record, $cm)];
        } finally {
            $lock->release();
        }
    }

    private function save_file(\stdClass $resource, \context_module $context, array $output): bool {
        global $USER;
        $fs = get_file_storage();
        $draftid = file_get_unused_draft_itemid();
        $usercontext = \context_user::instance($USER->id);
        $filename = 'moodle-output-' . $output['id'] . '.txt';
        $fs->create_file_from_string([
            'contextid' => $usercontext->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $draftid, 'filepath' => '/', 'filename' => $filename, 'mimetype' => 'text/plain',
        ], $output['text']);
        $resource->files = $draftid;
        $resource->display = RESOURCELIB_DISPLAY_DOWNLOAD;
        if (!resource_update_instance($resource, null)) {
            return false;
        }
        $fs->delete_area_files($usercontext->id, 'user', 'draft', $draftid);
        $file = $fs->get_file($context->id, 'mod_resource', 'content', 0, '/', $filename);
        return $file && hash_equals(sha1($output['text']), $file->get_contenthash());
    }

    private function can_release(\context_module $context): bool {
        return has_all_capabilities(['moodle/course:manageactivities', 'moodle/course:activityvisibility'], $context);
    }

    private function section(int $id): ?\section_info {
        foreach (get_fast_modinfo($this->course)->get_section_info_all() as $section) {
            if ((int) $section->id === $id) {
                return $section;
            }
        }
        return null;
    }

    private function receipt(int $outputid): ?\stdClass {
        global $DB;

        return $DB->get_record(self::TABLE, ['courseid' => $this->course->id, 'outputid' => $outputid]) ?: null;
    }

    private function native_activity(int $cmid): ?\stdClass {
        $cm = get_coursemodule_from_id('', $cmid, $this->course->id);
        return $cm && !$cm->deletioninprogress && in_array($cm->modname, ['resource', 'page'], true) ? $cm : null;
    }

    private function lock(int $outputid): ?\core\lock\lock {
        return \core\lock\lock_config::get_lock_factory('local_aiquizgen_mpexport')->get_lock((string) $outputid, 5) ?: null;
    }

    private function describe(\stdClass $record, \stdClass $cm): array {
        return [
            'id' => (int) $cm->id,
            'name' => $cm->name,
            'sectionId' => (int) $cm->section,
            'visible' => (bool) $cm->visible,
            'state' => $record->timereleased ? 'released' : 'hidden',
            'canRelease' => !$record->timereleased && !$cm->visible && $this->can_release(\context_module::instance($cm->id)),
            'url' => (new \moodle_url('/mod/' . $cm->modname . '/view.php', ['id' => $cm->id]))->out(false),
        ];
    }
}
