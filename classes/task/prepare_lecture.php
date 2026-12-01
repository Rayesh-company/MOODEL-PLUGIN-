<?php
// This file is part of Moodle - http://moodle.org/
// GNU General Public License, version 3 or later.

namespace local_aiquizgen\task;

use local_aiquizgen\learning_jobs;
use local_aiquizgen\learning_sources;
use local_aiquizgen\learning_worker;

defined('MOODLE_INTERNAL') || die();

/** Background transcription or document extraction; never publishes without teacher approval. */
final class prepare_lecture extends \core\task\adhoc_task {
    public function execute(): void {
        global $DB;
        $id = (int)$this->get_custom_data()->id;
        $lock = learning_jobs::lock('job_' . $id);
        try {
            $row = $DB->get_record(learning_sources::TABLE, ['id' => $id, 'status' => 'queued']);
            if (!$row) {
                return;
            }
            try {
                $userid = (int)$this->get_userid();
                $context = \context_course::instance($row->courseid);
                if (!$userid || !has_capability('local/aiquizgen:lecturemanage', $context, $userid) ||
                        !get_config('local_aiquizgen', $row->kind === 'media' ? 'enabletranscripts' : 'enableassistant')) {
                    throw new \moodle_exception('invalidsource', 'local_aiquizgen');
                }
                $file = learning_sources::live_file($row, $userid);
                if (!$file || !learning_sources::supported($file, $row->kind)) {
                    throw new \moodle_exception('invalidsource', 'local_aiquizgen');
                }
                if ($row->kind === 'media') {
                    $text = learning_worker::transcribe($file, $row->language);
                } else {
                    // Existing extractor handles course PDF and office documents.
                    $text = \local_aiquizgen\text_extractor::extract_text($file, learning_sources::MAXTEXT);
                }
                $text = trim($text);
                if ($text === '' || mb_strlen($text) > learning_sources::MAXTEXT ||
                        !learning_sources::live_file($row, $userid)) {
                    throw new \moodle_exception('invalidbody', 'local_aiquizgen');
                }
                $row->body = $text;
                $row->status = 'draft';
            } catch (\Throwable $e) {
                $row->body = null;
                $row->status = 'failed';
                mtrace('Rayesh learning source preparation failed. Check source, worker and permissions; no content logged.');
            }
            $row->timemodified = time();
            if ($DB->record_exists(learning_sources::TABLE, ['id' => $id])) {
                $DB->update_record(learning_sources::TABLE, $row);
            }
        } finally {
            $lock->release();
        }
    }
}
