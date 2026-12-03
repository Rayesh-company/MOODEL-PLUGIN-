<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore\task;

/** Dispatches pending quiz requests and reconciles running quiz jobs. */
final class reconcile_jobs extends \core\task\scheduled_task {
    #[\Override]
    public function get_name(): string {
        return get_string('processingjobs', 'local_rayeshcore');
    }

    #[\Override]
    public function execute(): void {
        \local_rayeshcore\course_jobs::run_pending('quiz');
    }
}
