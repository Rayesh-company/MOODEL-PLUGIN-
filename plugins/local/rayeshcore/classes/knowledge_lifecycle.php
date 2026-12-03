<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use core\lock\lock_config;
use moodle_exception;
use stdClass;

/** Rebuilds or retires exact backend knowledge copies from current Moodle release state. */
final class knowledge_lifecycle {
    /** Reconcile a bounded set without trusting stored source content or an old Moodle session. */
    public static function run_pending(): void {
        global $DB;

        $rows = $DB->get_records_select(course_knowledge::TABLE, 'state IN (?, ?, ?) AND timemodified <= ?',
            ['pending', 'ready', 'revoking', time() - MINSECS], 'timemodified ASC, id ASC', 'id, publicationid', 0, 20);
        $factory = lock_config::get_lock_factory('local_rayeshcore_knowledge');
        $deadline = hrtime(true) + 10_000_000_000;
        foreach ($rows as $item) {
            if (hrtime(true) >= $deadline) {
                break;
            }
            $lock = $factory->get_lock((string) $item->publicationid, 0);
            if (!$lock) {
                continue;
            }
            try {
                $row = $DB->get_record(course_knowledge::TABLE, ['id' => $item->id]);
                if (!$row || $row->state === 'revoked' || $row->timemodified > time() - MINSECS) {
                    continue;
                }
                try {
                    self::reconcile($row);
                } catch (moodle_exception) {
                    // Retry next eligible pass while retaining the original installation identity.
                    $DB->set_field(course_knowledge::TABLE, 'timemodified', time(), ['id' => $item->id]);
                }
            } finally {
                $lock->release();
            }
        }
    }

    /** Verify native Moodle facts independently of the current scheduled-task user. */
    private static function reconcile(stdClass $row): void {
        global $DB;

        \course_modinfo::clear_instance_cache((int) $row->courseid);
        $snapshot = $row->state === 'revoking' ? null
            : course_knowledge::indexable((int) $row->courseid, (int) $row->publicationid);
        if ($snapshot && $row->state === 'pending') {
            source_lifecycle::with_lock((int) $row->sourceid, static function () use ($row): void {
                $recheck = course_knowledge::indexable((int) $row->courseid, (int) $row->publicationid);
                if (!$recheck) {
                    throw new moodle_exception('sourceunavailable', 'local_rayeshcore');
                }
                course_knowledge::write_snapshot($row, $recheck);
            });
        }
        if (!$snapshot) {
            $DB->update_record(course_knowledge::TABLE, (object) [
                'id' => $row->id, 'state' => 'revoking', 'timemodified' => time(),
            ]);
            course_knowledge::revoke_snapshot($row);
            $state = 'revoked';
        } else {
            $state = 'ready';
        }
        $DB->update_record(course_knowledge::TABLE, (object) [
            'id' => $row->id, 'state' => $state, 'timemodified' => time(),
        ]);
    }
}
