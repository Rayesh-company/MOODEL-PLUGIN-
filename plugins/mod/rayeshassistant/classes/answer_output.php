<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace mod_rayeshassistant;

use html_writer;
use moodle_url;

/** Renders released learner responses and exact source evidence as plain text. */
final class answer_output {
    /** Render a buffered response as a native Moodle fragment. */
    public static function render(array $response, ?string $headingid = 'assistant-response'): string {
        $status = $response['status'];
        $heading = get_string('assistantresponse', 'mod_rayeshassistant');
        $attributes = $headingid === null ? [] : ['id' => $headingid, 'tabindex' => '-1', 'autofocus' => 'autofocus'];
        $output = html_writer::tag('h2', s($heading), $attributes + ['class' => 'h4 mb-3']);
        if (isset($response['generated'])) {
            return $output . self::generated($response['generated'], $response['citations'], $response['assistantcmid']);
        }
        if ($status !== 'grounded') {
            $message = match ($response['reason'] ?? null) {
                'explain_unavailable' => 'response_explain_unavailable',
                'transcript_too_large' => 'response_transcript_too_large',
                default => 'response_' . $status,
            };
            return $output . html_writer::tag('p', s(get_string($message, 'mod_rayeshassistant')), ['role' => 'status']);
        }
        $hints = $response['mode'] === 'hints';
        $message = $hints || empty($response['references']) ? 'response_' . $response['mode'] : 'response_references';
        $output .= html_writer::tag('p', s(get_string($message, 'mod_rayeshassistant')));
        $citations = [];
        foreach ($response['citations'] as $citation) {
            $range = self::time($citation['startMs']) . ' – ' . self::time($citation['endMs']);
            $source = new moodle_url('/mod/resource/view.php', ['id' => $citation['cmid']]);
            $link = html_writer::link($source, s(get_string($hints ? 'hintsource' : 'citation', 'mod_rayeshassistant',
                $hints ? "\u{2066}$range\u{2069}" : $range)));
            $citations[] = $hints ? $link : html_writer::tag('blockquote', s($citation['text']),
                ['lang' => $citation['language'], 'dir' => 'auto']) . $link;
        }
        $output .= html_writer::alist($citations, [], 'ol');
        if ($hints) {
            $output .= html_writer::tag('p', s(get_string('hintnextstep', 'mod_rayeshassistant')), ['class' => 'mb-0']);
        }
        return $output;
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
            $content = html_writer::tag('h3', s(get_string('generated_' . $name, 'mod_rayeshassistant')), ['class' => 'h5']);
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
        $range = self::time($citation['startMs']) . ' – ' . self::time($citation['endMs']);
        $summary = html_writer::tag('summary', s(get_string('showexcerpt', 'mod_rayeshassistant',
            "\u{2066}$range\u{2069}")), ['class' => 'small']);
        $quote = html_writer::tag('blockquote', s($citation['text']), ['lang' => $citation['language'], 'dir' => 'auto', 'class' => 'mb-1']);
        $source = new moodle_url('/mod/rayeshassistant/transcript.php', [
            'id' => $assistantcmid, 'publication' => $citation['publicationId'], 'fingerprint' => $citation['fingerprint'],
        ]);
        $link = html_writer::link($source, s(get_string('opentranscript', 'mod_rayeshassistant', $citation['title'])));
        return html_writer::tag('details', $summary . html_writer::div($quote . $link, 'mt-2'), ['class' => 'mb-2']);
    }

    /** @return string Exact visible millisecond anchor. */
    private static function time(int $milliseconds): string {
        return sprintf('%02d:%02d.%03d', intdiv($milliseconds, 60000), intdiv($milliseconds % 60000, 1000), $milliseconds % 1000);
    }
}
