<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace mod_rayeshassistant;

use html_writer;
use moodle_url;
use local_aiquizgen\assistant_clarification;

/** Renders released learner responses and exact source evidence as plain text. */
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
        if (isset($response['generated'])) {
            return $output . self::generated($response['generated'], $response['citations'], $cmid);
        }
        if ($status === 'grounded' && $response['mode'] === 'hints') {
            return $output . self::hints($response['citations']);
        }
        if (!in_array($status, ['grounded', 'general', 'clarify'], true)) {
            $message = match ($response['reason'] ?? null) {
                'explain_unavailable' => 'response_explain_unavailable',
                'transcript_too_large' => 'response_transcript_too_large',
                default => 'response_' . $status,
            };
            return $output . html_writer::tag('p', s(get_string($message, 'mod_rayeshassistant')),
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
            $message = empty($response['references']) ? 'response_' . $response['mode'] : 'response_references';
            $output .= html_writer::tag('p', s(get_string($message, 'mod_rayeshassistant')));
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

    /** Show where the learner can look without revealing the source excerpt. */
    private static function hints(array $citations): string {
        $items = [];
        foreach ($citations as $citation) {
            $range = citation_link::range($citation);
            $source = new moodle_url('/mod/resource/view.php', ['id' => $citation['cmid']]);
            $items[] = html_writer::link($source,
                s(get_string('hintsource', 'mod_rayeshassistant', $range)));
        }
        return html_writer::tag('p', s(get_string('response_hints', 'mod_rayeshassistant')))
            . html_writer::alist($items, [], 'ol')
            . html_writer::tag('p', s(get_string('hintnextstep', 'mod_rayeshassistant')), ['class' => 'mb-0']);
    }

    /** Show the teaching response first and attach each excerpt to the block it supports. */
    private static function generated(array $candidate, array $citations, int $assistantcmid): string {
        $output = '';
        $sections = [
            'directanswer' => $candidate['directAnswer'] === null ? [] : [$candidate['directAnswer']],
            'explanation' => $candidate['explanation'],
            'illustration' => $candidate['example'] === null ? [] : [$candidate['example']],
            'clarification' => $candidate['clarifyingQuestion'] === null ? [] : [$candidate['clarifyingQuestion']],
            'limitations' => $candidate['limitations'],
        ];
        foreach ($sections as $name => $blocks) {
            if (!$blocks) {
                continue;
            }
            $content = html_writer::tag('h4', s(get_string('generated_' . $name, 'mod_rayeshassistant')), ['class' => 'h5']);
            foreach ($blocks as $block) {
                $content .= html_writer::tag('p', s($block['text']),
                    ['lang' => $candidate['language'], 'dir' => 'auto', 'class' => 'mb-2']);
                foreach ($block['evidenceIds'] as $id) {
                    $content .= self::excerpt($citations[$id], $assistantcmid);
                }
            }
            $output .= html_writer::tag('section', $content, ['class' => 'mb-3', 'data-region' => 'assistant-' . $name]);
        }
        return $output;
    }

    /** Give keyboard users a native reveal control with a separate authorized transcript link. */
    private static function excerpt(array $citation, int $assistantcmid): string {
        $range = citation_link::range($citation);
        $summary = html_writer::tag('summary', s(get_string('showexcerpt', 'mod_rayeshassistant',
            "\u{2066}$range\u{2069}")), ['class' => 'small']);
        $quote = html_writer::tag('blockquote', s($citation['text']), ['lang' => $citation['language'], 'dir' => 'auto', 'class' => 'mb-1']);
        $source = new moodle_url('/mod/rayeshassistant/transcript.php', [
            'id' => $assistantcmid, 'publication' => $citation['publicationId'], 'fingerprint' => $citation['fingerprint'],
        ]);
        $link = html_writer::link($source, s(get_string('opentranscript', 'mod_rayeshassistant', $citation['title'])));
        return html_writer::tag('details', $summary . html_writer::div($quote . $link, 'mt-2'), ['class' => 'mb-2']);
    }

    /** Render a Moodle-owned question in the current interface language. */
    public static function clarification_text(mixed $value): string {
        $option = assistant_clarification::normalize($value);
        return $option === '' ? '' : get_string('clarification_' . $option, 'mod_rayeshassistant');
    }
}
