<?php
// This file is part of Moodle - http://moodle.org/
// GNU General Public License, version 3 or later.

namespace local_aiquizgen;

defined('MOODLE_INTERNAL') || die();

final class learning_navigation {
    public static function extend(\core\hook\navigation\secondary_extend $hook): void {
        global $PAGE;
        $context = $PAGE->context;
        if ($context->contextlevel !== CONTEXT_COURSE || $context->instanceid == SITEID || isguestuser()) {
            return;
        }
        $nav = $hook->get_secondaryview();
        foreach (['transcripts' => 'lectureview', 'assistant' => 'assistantuse'] as $mode => $cap) {
            if (!get_config('local_aiquizgen', 'enable' . $mode) ||
                    !has_capability('local/aiquizgen:' . $cap, $context)) {
                continue;
            }
            $key = 'local_aiquizgen_' . $mode;
            if (!$nav->get($key)) {
                $nav->add(get_string($mode, 'local_aiquizgen'),
                    new \moodle_url('/local/aiquizgen/learning.php', ['id' => $context->instanceid, 'mode' => $mode]),
                    \navigation_node::TYPE_CUSTOM, null, $key);
            }
        }
    }
}
