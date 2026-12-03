<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore\task;

use local_rayeshcore\source_lifecycle;

/** Reconciles registered sources against current Moodle visibility and content. */
final class reconcile_sources extends \core\task\scheduled_task {
    public function get_name(): string {
        return get_string('sourcelifecycletask', 'local_rayeshcore');
    }

    public function execute(): void {
        source_lifecycle::run_pending();
    }
}
