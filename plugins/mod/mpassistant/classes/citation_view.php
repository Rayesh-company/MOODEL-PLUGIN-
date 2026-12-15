<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace mod_mpassistant;

use html_writer;
use moodle_url;

/** Render permitted citation previews and original Moodle links. */
final class citation_view {
    /** A student opens the preview before seeing its excerpt or the original-file button. */
    public static function learner_links(int $cmid, array $turn, array $scope, array $labels, ?preview $preview = null): string {
        $html = '';
        foreach (array_values($turn['citations']) as $index => $ref) {
            $source = $scope[$ref['key']];
            $label = '<bdi>' . s($source['title']) . '</bdi>';
            if ($source['excerpt'] || !empty($source['url'])) {
                $where = $ref['page'] ? $labels['page'] . ' ' . $ref['page'] : '¶ ' . $ref['paragraph'];
                $params = ['id' => $cmid, 'turn' => $turn['id'], 'citation' => $index + 1];
                if ($preview) {
                    $params['preview'] = $preview->token;
                }
                $url = new moodle_url('/mod/mpassistant/citation.php', $params);
                $label = html_writer::link($url, $label . ' · ' . s($where), ['class' => 'mp-citation-link']);
            }
            if (!empty($ref['reviewed'])) {
                $label .= html_writer::span(s($labels['reviewedscan']), 'mp-partial');
            } else if (!empty($ref['partial'])) {
                $label .= html_writer::span(s($labels['partialshort']), 'mp-partial', ['title' => $labels['partialpdf']]);
            }
            $number = html_writer::span($labels['source'] . ' ' . ($index + 1), 'mp-source-index');
            $html .= html_writer::div($number . $label, 'mp-ref');
        }
        if ($html === '') {
            return '';
        }
        $title = $labels['sources'] . ' (' . count($turn['citations']) . ')';
        if (array_filter(array_column($turn['citations'], 'partial'))) {
            $title .= html_writer::span($labels['partialpdf'], 'mp-partial');
        }
        return html_writer::tag('details', html_writer::tag('summary', $title) . $html, ['class' => 'mp-sources']);
    }

    public static function render(array $citations, array $scope, array $labels): string {
        $html = '';
        foreach ($citations as $ref) {
            $source = $scope[$ref['key']];
            $where = $ref['page'] ? $labels['page'] . ' ' . $ref['page'] : '¶ ' . $ref['paragraph'];
            $label = '<bdi>' . s($source['title']) . '</bdi>';
            if (!empty($ref['reviewed'])) {
                $label .= ' · ' . s($labels['reviewedscan']);
            } else if (!empty($ref['partial'])) {
                $label .= ' · ' . s($labels['partialpdf']);
            }
            if (!$source['excerpt'] && empty($source['url'])) {
                $html .= html_writer::div($label, 'mp-ref');
                continue;
            }
            $html .= '<details class="mp-ref"><summary>' . $label . ' · ' . s($where) . '</summary>';
            if ($source['excerpt']) {
                $html .= html_writer::tag('blockquote', s($ref['quote']), ['dir' => 'auto']);
            }
            if (!empty($source['url'])) {
                $html .= html_writer::link($source['url'], $labels['open'], ['class' => 'btn btn-outline-primary btn-sm']);
            }
            $html .= '</details>';
        }
        return $html;
    }
}
