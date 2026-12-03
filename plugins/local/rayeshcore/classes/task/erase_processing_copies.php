<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore\task;

/** Retries detached processing cleanup requested by Moodle privacy operations. */
final class erase_processing_copies extends \core\task\scheduled_task {
    #[\Override]
    public function get_name(): string {
        return get_string('processing_erasure_task', 'local_rayeshcore');
    }

    #[\Override]
    public function execute(): void {
        \local_rayeshcore\privacy\processing_erasure::run_pending();
    }
}
