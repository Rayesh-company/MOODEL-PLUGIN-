<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace mod_mpassistant\task;

use core\task\scheduled_task;
use mod_mpassistant\conversation_history;
use mod_mpassistant\usage;

/** Removes personal history and usage records at their respective retention boundaries. */
final class purge_history extends scheduled_task {
    #[\Override]
    public function get_name(): string {
        return get_string('taskpurgehistory', 'mod_mpassistant');
    }

    #[\Override]
    public function execute(): void {
        conversation_history::purge_expired();
        usage::purge_expired();
    }
}
