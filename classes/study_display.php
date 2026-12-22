<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License v3 or later.

namespace local_aiquizgen;

/** Enhance only activities released by Moodle Plus, including earlier exports. */
final class study_display {
    public static function load(\core\hook\output\before_standard_head_html_generation $hook): void {
        global $PAGE, $DB, $CFG;
        if ($PAGE->pagetype === 'mod-resource-view' && $PAGE->cm &&
                moodle_plus_access::is_enabled_for((int)$PAGE->course->id)) {
            $context = \context_module::instance($PAGE->cm->id);
            $file = get_file_storage()->get_file($context->id, 'mod_resource', 'content', 0, '/', 'sedaye-jozve-ai-01.mp3');
            if ($file && $file->get_sortorder() == 1 && has_capability('mod/resource:view', $context)) {
                $hook->add_html(\html_writer::tag('script', '', [
                    'type' => 'module', 'src' => $CFG->wwwroot . '/local/aiquizgen/study/podcast.js',
                    'data-mp-audio' => $CFG->wwwroot . '/local/aiquizgen/podcast.php?id=' . $PAGE->cm->id,
                ]));
            }
            return;
        }
        if (!in_array($PAGE->pagetype, ['mod-page-view', 'mod-quiz-view', 'mod-quiz-attempt', 'mod-quiz-review',
                'mod-quiz-reviewquestion'], true) || !$PAGE->cm) {
            return;
        }
        $params = ['cmid' => $PAGE->cm->id, 'courseid' => $PAGE->course->id];
        if ($PAGE->cm->modname === 'quiz') {
            if (!$DB->record_exists_select(moodle_plus_quizzes::TABLE,
                    'cmid = :cmid AND courseid = :courseid AND released > 0', $params)) {
                return;
            }
            if ($PAGE->pagetype === 'mod-quiz-view') {
                $hook->add_html(guide::script('quiz'));
                return;
            }
            $script = 'quiz_display';
        } else {
            $type = $DB->get_field_sql('SELECT o.transformationid
                  FROM {local_aiquizgen_mpexport} e
                  JOIN {local_aiquizgen_mpoutput} o ON o.id = e.outputid AND o.courseid = e.courseid
                 WHERE e.cmid = :cmid AND e.courseid = :courseid AND e.timereleased > 0', $params);
            $script = match ($type) {
                'transformation:moodle_flashcards' => 'flashcards',
                'transformation:moodle_mind_map' => 'map_links',
                default => null,
            };
            if ($type) {
                $hook->add_html(guide::script($script === 'map_links' ? 'map' : ($script ?? 'reading')));
            }
            if (!$script) {
                return;
            }
        }
        $base = $CFG->wwwroot . '/local/aiquizgen/study/';
        if ($script === 'flashcards') {
            $hook->add_html(\html_writer::empty_tag('link', ['rel' => 'stylesheet', 'href' => $base . 'flashcards.css']));
        }
        $hook->add_html(\html_writer::tag('script', '', ['type' => 'module', 'src' => $base . $script . '.js']));
    }
}
