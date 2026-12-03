<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore\privacy;

use core\lock\lock_config;
use local_rayeshcore\processing_client;
use moodle_exception;
use stdClass;

/** Durable, content-free cleanup of a processing submission. */
final class processing_erasure {
    public const NOT_DISPATCHED = 'not_dispatched';
    /** @var string Local outbox and anonymous acknowledgements. */
    private const TABLE = 'local_rayeshcore_erasure';

    /**
     * Queue cleanup while the caller holds the job lock and before deleting the job in the same transaction.
     *
     * @param stdClass $job original Moodle job
     */
    public static function enqueue(stdClass $job): void {
        global $DB;

        if (!preg_match('/\A[0-9a-f]{48}\z/', $job->requestkey ?? '')) {
            throw new \coding_exception('Missing processing erasure key.');
        }
        $origin = $job->processingorigin ?? null;
        $DB->insert_record(self::TABLE, (object) ['requestkey' => $job->requestkey,
            'processingorigin' => $origin, 'nextattempt' => time()]);
    }

    /** Run a bounded set of cleanup attempts and expire older anonymous acknowledgements. */
    public static function run_pending(): void {
        global $DB;

        $lock = lock_config::get_lock_factory('local_rayeshcore_erasure')->get_lock('outbox', 0);
        if (!$lock) {
            return;
        }
        try {
            $now = time();
            $DB->delete_records_select(self::TABLE, 'timecompleted < ?', [$now - 30 * DAYSECS]);
            $rows = $DB->get_records_select(self::TABLE, 'timecompleted IS NULL AND nextattempt <= ?', [$now],
                'nextattempt ASC, id ASC', '*', 0, 20);
            $deadline = hrtime(true) + 10_000_000_000;
            foreach ($rows as $row) {
                if (hrtime(true) >= $deadline) {
                    break;
                }
                try {
                    if ($row->processingorigin !== self::NOT_DISPATCHED) {
                        if ($row->processingorigin === null) {
                            throw new moodle_exception('processingunavailable', 'local_rayeshcore');
                        }
                        processing_client::erase_submission($row->requestkey, $row->processingorigin);
                    }
                    $DB->update_record(self::TABLE, (object) ['id' => $row->id, 'requestkey' => null,
                        'processingorigin' => null,
                        'attempts' => 0, 'nextattempt' => 0, 'timecompleted' => time()]);
                } catch (moodle_exception) {
                    $attempts = min((int) $row->attempts + 1, 10);
                    $DB->update_record(self::TABLE, (object) ['id' => $row->id, 'attempts' => $attempts,
                        'nextattempt' => time() + min(2 ** $attempts * MINSECS, HOURSECS)]);
                }
            }
        } finally {
            $lock->release();
        }
    }
}
