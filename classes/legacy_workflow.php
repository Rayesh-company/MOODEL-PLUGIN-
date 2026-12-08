<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_aiquizgen;

use core\lock\lock_config;

/** Limits the legacy workflow to standalone installations. */
final class legacy_workflow {
    /**
     * Check whether this site uses the standalone quiz workflow.
     *
     * @return bool
     */
    public static function available(): bool {
        return !get_config('local_rayeshcore', 'version') || (bool) get_config('local_rayeshcore', 'enablequizgenerator');
    }

    /** Require the standalone workflow after checking the actor's Moodle rights. */
    public static function require_available(): void {
        if (!self::available()) {
            throw new \moodle_exception('legacystudiorequired', 'local_aiquizgen');
        }
    }

    /**
     * Serialize a short change to a course's legacy authoring sessions against privacy erasure.
     *
     * @param int $courseid native course ID
     * @param callable $write Moodle database change
     * @return mixed writing callback result
     */
    public static function write_sessions(int $courseid, callable $write): mixed {
        global $DB;

        $lock = lock_config::get_lock_factory('local_aiquizgen_sessions')->get_lock((string) $courseid, 10);
        if (!$lock) {
            throw new \moodle_exception('privacy:busy', 'local_aiquizgen');
        }
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $result = $write();
            } catch (\Throwable $exception) {
                $transaction->rollback($exception);
            }
            $transaction->allow_commit();
            return $result;
        } finally {
            $lock->release();
        }
    }
}
