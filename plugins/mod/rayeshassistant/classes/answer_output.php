<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace mod_rayeshassistant;

use html_writer;
use local_aiquizgen\assistant_clarification;

/** Renders exact learner-visible evidence without interpreting source content as markup. */
final class answer_output {
    /** Render a buffered response as a native Moodle fragment. */
    public static function render(int $cmid, array $response, string $headingid = 'assistant-response'): string {
        $status = $response['status'];
        $heading = get_string('assistantresponse', 'mod_rayeshassistant');
        $attributes = ['id' => $headingid];
        if ($headingid === 'assistant-response') {
            $attributes += ['tabindex' => '-1', 'autofocus' => 'autofocus'];
        }
        $output = html_writer::tag('h3', s($heading), $attributes);
        if (!in_array($status, ['grounded', 'general', 'clarify'], true)) {
            return $output . html_writer::tag('p', s(get_string('response_' . $status, 'mod_rayeshassistant')),
                ['role' => 'status']);
        }
        $citations = $response['citations'];
        $prefix = "$headingid-citation-";
        $hasanswer = !empty($response['answer']);
        $cited = [];
        if ($hasanswer) {
            $link = static function (array $marker) use ($citations, $prefix, &$cited): string {
                $number = (int) $marker[1];
                if (!isset($citations[$number - 1])) {
                    return $marker[0];
                }
                $cited[$number] = true;
                return html_writer::link("#$prefix$number", $marker[0],
                    ['aria-label' => get_string('citationjump', 'mod_rayeshassistant', $number), 'dir' => 'ltr']);
            };
            $body = preg_replace_callback('/\[([0-9]+)\]/', $link, nl2br(s($response['answer'])));
            $output .= html_writer::div($body, 'assistant-answer mb-3', ['dir' => 'auto']);
        } else if ($status === 'grounded') {
            $output .= html_writer::tag('p', s(get_string('response_' . $response['mode'], 'mod_rayeshassistant')));
        }
        if (!empty($response['general'])) {
            $output .= html_writer::tag('h4', s(get_string('generalknowledge', 'mod_rayeshassistant')))
                . html_writer::div(nl2br(s($response['general'])), 'assistant-general mb-3', ['dir' => 'auto']);
        }
        $clarification = self::clarification_text($response['clarification'] ?? null);
        if ($clarification !== '') {
            $output .= html_writer::tag('p', s($clarification), ['dir' => 'auto', 'class' => 'assistant-clarification']);
        }
        if (!$hasanswer && $status !== 'grounded') {
            return $output;
        }
        $items = '';
        foreach ($citations as $index => $citation) {
            $number = $index + 1;
            if ($hasanswer && !isset($cited[$number])) {
                continue;
            }
            $excerpt = html_writer::tag('blockquote', nl2br(s($citation['text'])),
                ['lang' => $citation['language'], 'dir' => 'auto'])
                . html_writer::link(citation_link::url($cmid, $citation),
                    s(get_string('citation', 'mod_rayeshassistant', citation_link::range($citation))));
            $items .= html_writer::tag('li', $excerpt,
                ['id' => "$prefix$number", 'value' => $number, 'tabindex' => '-1', 'class' => 'assistant-citation']);
        }
        return $items === '' ? $output : $output . html_writer::tag('ol', $items);
    }

    /** Render a Moodle-owned question in the current interface language. */
    public static function clarification_text(mixed $value): string {
        $option = assistant_clarification::normalize($value);
        return $option === '' ? '' : get_string('clarification_' . $option, 'mod_rayeshassistant');
    }
}
