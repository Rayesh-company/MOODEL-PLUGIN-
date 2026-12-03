<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace mod_rayeshassistant\task;

use core\task\scheduled_task;
use mod_rayeshassistant\conversation_history;

/** Removes expired personal history using the activity's current retention settings. */
final class purge_history extends scheduled_task {
    #[\Override]
    public function get_name(): string {
        return get_string('taskpurgehistory', 'mod_rayeshassistant');
    }

    #[\Override]
    public function execute(): void {
        conversation_history::purge_expired();
    }
}
