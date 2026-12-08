<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace mod_rayeshassistant;

use html_writer;
use moodle_url;

/** Renders exact learner-visible evidence without interpreting source content as markup. */
final class answer_output {
    /** Render a buffered response as a native Moodle fragment. */
    public static function render(array $response, ?string $headingid = 'assistant-response'): string {
        $status = $response['status'];
        $heading = get_string('assistantresponse', 'mod_rayeshassistant');
        $attributes = $headingid === null ? [] : ['id' => $headingid, 'tabindex' => '-1', 'autofocus' => 'autofocus'];
        $output = html_writer::tag('h3', s($heading), $attributes);
        if (!in_array($status, ['grounded', 'general', 'clarify'], true)) {
            return $output . html_writer::tag('p', s(get_string('response_' . $status, 'mod_rayeshassistant')), ['role' => 'status']);
        }
        $output .= !empty($response['answer'])
            ? html_writer::div(nl2br(s($response['answer'])), 'assistant-answer mb-3', ['dir' => 'auto'])
            : ($status === 'grounded' ? html_writer::tag('p', s(get_string('response_' . $response['mode'], 'mod_rayeshassistant'))) : '');
        if (!empty($response['general'])) {
            $output .= html_writer::tag('h4', s(get_string('generalknowledge', 'mod_rayeshassistant')))
                . html_writer::div(nl2br(s($response['general'])), 'assistant-general mb-3', ['dir' => 'auto']);
        }
        if (!empty($response['clarification'])) {
            $output .= html_writer::tag('p', s($response['clarification']), ['dir' => 'auto']);
        }
        if (empty($response['answer']) && $status !== 'grounded') {
            return $output;
        }
        $citations = [];
        foreach ($response['citations'] as $citation) {
            $range = isset($citation['paragraph']) ? get_string($citation['page'] ? 'documentpage' : 'documentparagraph',
                'mod_rayeshassistant', (object) $citation)
                : self::time($citation['startMs']) . ' – ' . self::time($citation['endMs']);
            $source = new moodle_url('/mod/resource/view.php', ['id' => $citation['cmid']]);
            $citations[] = html_writer::tag('blockquote', s($citation['text']), ['lang' => $citation['language'], 'dir' => 'auto'])
                . html_writer::link($source, s(get_string('citation', 'mod_rayeshassistant', $range)));
        }
        return $output . html_writer::alist($citations, [], 'ol');
    }

    /** @return string Exact visible millisecond anchor. */
    private static function time(int $milliseconds): string {
        return sprintf('%02d:%02d.%03d', intdiv($milliseconds, 60000), intdiv($milliseconds % 60000, 1000), $milliseconds % 1000);
    }
}
