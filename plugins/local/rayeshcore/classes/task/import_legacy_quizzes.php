<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore\task;

use core\task\scheduled_task;
use local_rayeshcore\legacy_quiz_import;

/** Reconciles historical metadata after installation and during cutover. */
final class import_legacy_quizzes extends scheduled_task {
    #[\Override]
    public function get_name(): string {
        return get_string('legacyhistory', 'local_rayeshcore');
    }

    #[\Override]
    public function execute(): void {
        legacy_quiz_import::run();
    }
}
