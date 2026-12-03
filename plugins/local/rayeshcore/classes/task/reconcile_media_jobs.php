<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore\task;

/** Reconciles uploads and results outside the quiz task budget. */
final class reconcile_media_jobs extends \core\task\scheduled_task {
    #[\Override]
    public function get_name(): string {
        return get_string('processingmediajobs', 'local_rayeshcore');
    }

    #[\Override]
    public function execute(): void {
        \local_rayeshcore\course_jobs::run_pending('media');
    }
}
