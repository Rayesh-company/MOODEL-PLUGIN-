<?php
// This file is part of Moodle - http://moodle.org/
// GNU General Public License, version 3 or later.

namespace local_aiquizgen;

defined('MOODLE_INTERNAL') || die();

final class learning_jobs {
    public static function lock(string $key): \core\lock\lock {
        $factory = \core\lock\lock_config::get_lock_factory('local_aiquizgen_learning');
        $lock = $factory->get_lock($key, 2);
        if (!$lock) {
            throw new \moodle_exception('learningbusy', 'local_aiquizgen');
        }
        return $lock;
    }

    public static function queue(int $courseid, int $fileid, int $userid, string $kind, string $language): void {
        global $DB;
        $context = \context_course::instance($courseid);
        require_capability('local/aiquizgen:lecturemanage', $context, $userid);
        if (!in_array($kind, ['media', 'document'], true) ||
                !in_array($language, ['auto', 'fa', 'en'], true) ||
                !get_config('local_aiquizgen', $kind === 'media' ? 'enabletranscripts' : 'enableassistant')) {
            throw new \invalid_parameter_exception('Invalid or disabled learning module');
        }
        $file = learning_sources::file($courseid, $fileid, $userid);
        if (!$file || !learning_sources::supported($file, $kind)) {
            throw new \moodle_exception('invalidsource', 'local_aiquizgen');
        }
        if ($kind === 'media') {
            learning_worker::executable();
        }
        $lock = self::lock('file_' . $fileid);
        try {
            $identity = ['fileid' => $fileid, 'contenthash' => $file->get_contenthash(), 'kind' => $kind];
            if ($DB->record_exists(learning_sources::TABLE, $identity)) {
                return;
            }
            $transaction = $DB->start_delegated_transaction();
            $id = $DB->insert_record(learning_sources::TABLE, (object)($identity + [
                'courseid' => $courseid, 'cmid' => \context::instance_by_id($file->get_contextid())->instanceid,
                'language' => $language, 'status' => 'queued', 'timecreated' => time(), 'timemodified' => time(),
            ]));
            $task = new \local_aiquizgen\task\prepare_lecture();
            $task->set_userid($userid);
            $task->set_custom_data(['id' => $id]);
            \core\task\manager::queue_adhoc_task($task, true);
            $transaction->allow_commit();
        } finally {
            $lock->release();
        }
    }

    public static function update(int $courseid, int $id, int $userid, string $kind, string $action, string $body): void {
        global $DB;
        require_capability('local/aiquizgen:lecturemanage', \context_course::instance($courseid), $userid);
        $lock = self::lock('job_' . $id);
        try {
            $row = $DB->get_record(learning_sources::TABLE, ['id' => $id, 'courseid' => $courseid, 'kind' => $kind],
                '*', MUST_EXIST);
            if ($action === 'delete') {
                $DB->delete_records(learning_sources::TABLE, ['id' => $id]);
                return;
            }
            if (!in_array($action, ['save', 'publish', 'unpublish'], true) ||
                    !in_array($row->status, ['draft', 'published'], true) ||
                    !learning_sources::live_file($row, $userid)) {
                throw new \moodle_exception('invalidsource', 'local_aiquizgen');
            }
            $body = trim($body);
            if ($body === '' || mb_strlen($body) > learning_sources::MAXTEXT) {
                throw new \moodle_exception('invalidbody', 'local_aiquizgen');
            }
            // Editing a published record requires explicit publication again.
            $row->body = $body;
            $row->status = $action === 'publish' ? 'published' : 'draft';
            $row->timemodified = time();
            $DB->update_record(learning_sources::TABLE, $row);
        } finally {
            $lock->release();
        }
    }
}
