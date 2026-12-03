<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore\task;

/** Retries and revokes backend knowledge copies using current Moodle authority. */
final class reconcile_knowledge extends \core\task\scheduled_task {
    #[\Override]
    public function get_name(): string {
        return get_string('courseknowledge', 'local_rayeshcore');
    }

    #[\Override]
    public function execute(): void {
        \local_rayeshcore\knowledge_lifecycle::run_pending();
    }
}
