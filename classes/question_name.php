<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License v3 or later.

namespace local_aiquizgen;

/** Builds a short Question Bank label from reviewed plain text. */
final class question_name {
    public static function from_text(string $text, int $number): string {
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        preg_match_all('/\X/u', $text, $clusters);
        $name = '';
        $remaining = 80;
        foreach ($clusters[0] as $cluster) {
            $length = mb_strlen($cluster, 'UTF-8');
            if ($length > $remaining) {
                break;
            }
            $name .= $cluster;
            $remaining -= $length;
        }
        $name = preg_replace('/[\s\p{Cf}]+$/u', '', $name);
        return $name !== '' ? $name : get_string('questionno', 'question', $number);
    }
}
