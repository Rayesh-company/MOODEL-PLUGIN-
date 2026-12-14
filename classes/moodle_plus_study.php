<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_aiquizgen;

/** Build a self-contained Moodle Page. Excerpts always require a separate access check. */
final class moodle_plus_study {
    private const CARDS = 'transformation:moodle_flashcards';
    private const GUIDE = 'transformation:moodle_study_guide';
    private const MAP = 'transformation:moodle_mind_map';

    public static function supports(array $output): bool {
        return self::is_reflection($output) || in_array($output['transformationId'], [self::CARDS, self::GUIDE, self::MAP], true);
    }

    private static function is_reflection(array $output): bool {
        return ($output['title'] ?? '') === 'Reflection Questions'
            && preg_match('/\A# [^\r\n]+\n\n## 〔1〕 [^\r\n]+\n\n> [^\r\n]+\n\n〔1〕 /u', $output['text'] ?? '') === 1;
    }

    /** Parse the numbered formats produced by the study and mind map transformations. */
    public static function parse(array $output): ?array {
        if (!self::supports($output)) {
            return null;
        }
        $guide = $output['transformationId'] === self::GUIDE;
        $lines = explode("\n\n", trim(str_replace("\r\n", "\n", $output['text'])));
        if ($output['transformationId'] === self::MAP) {
            return self::parse_map($lines);
        }
        foreach ($lines as $line) {
            if (trim($line) === '' || strpbrk($line, "\r\n") !== false) {
                return null;
            }
        }
        if (self::is_reflection($output)) {
            $count = count($lines) - 1;
            if ($count < 3 || $count % 3 || $count > 15) {
                return null;
            }
            $items = [];
            for ($i = 1; $i < count($lines); $i += 3) {
                $number = count($items) + 1;
                if (!preg_match('/^## 〔' . $number . '〕 (.+)$/u', $lines[$i], $question)
                        || !preg_match('/^> (.+)$/u', $lines[$i + 1], $hint)
                        || !preg_match('/^〔' . $number . '〕 (.+)$/u', $lines[$i + 2], $citation)) {
                    return null;
                }
                $items[$number] = ['heading' => $question[1], 'explanation' => $hint[1], 'citation' => $citation[1]];
            }
            return ['title' => substr($lines[0], 2), 'goal' => null, 'reflection' => true, 'items' => $items];
        }
        $start = $guide ? 2 : 1;
        $count = count($lines) - $start;
        if ($count < 4 || $count % 4 || $count > ($guide ? 24 : 48)
                || !preg_match('/^# (.+)$/u', $lines[0], $title)
                || ($guide && !preg_match('/^> (.+)$/u', $lines[1], $goal))) {
            return null;
        }
        $items = [];
        for ($i = $start; $i < count($lines); $i += 4) {
            $number = count($items) + 1;
            if (!preg_match('/^## 〔' . $number . '〕 (.+)$/u', $lines[$i], $heading)
                    || !preg_match('/^\*\*(.+)\*\*$/u', $lines[$i + ($guide ? 3 : 1)], $detail)
                    || !preg_match('/^> (.+)$/u', $lines[$i + ($guide ? 2 : 3)], $citation)) {
                return null;
            }
            $items[$number] = [
                'heading' => $heading[1], 'detail' => $detail[1],
                'explanation' => $lines[$i + ($guide ? 1 : 2)], 'citation' => $citation[1],
            ];
        }
        return ['title' => $title[1], 'goal' => $guide ? $goal[1] : null, 'items' => $items];
    }

    /** Keep one flat citation index for the access check and a separate tree of point numbers for rendering. */
    private static function parse_map(array $parts): ?array {
        if (count($parts) !== 3 || !preg_match('/\A# ([^\r\n]+)\z/u', $parts[0], $title)) {
            return null;
        }
        $points = explode("\n", $parts[1]);
        $references = explode("\n", $parts[2]);
        if (count($points) !== count($references) || count($points) > 42) {
            return null;
        }
        $items = [];
        $branches = [];
        $parent = null;
        foreach ($points as $index => $line) {
            $id = $index + 1;
            if (!preg_match('/\A(  )?- ([^\r\n]+) 〔' . $id . '〕\z/u', $line, $label)
                    || !preg_match('/\A〔' . $id . '〕 ([^\r\n]+)\z/u', $references[$index], $citation)
                    || trim($label[2]) === '' || trim($citation[1]) === '') {
                return null;
            }
            if ($label[1] === '') {
                if (count($branches) >= 7) {
                    return null;
                }
                $parent = $id;
                $branches[$parent] = [];
            } else {
                if ($parent === null || count($branches[$parent]) >= 5) {
                    return null;
                }
                $branches[$parent][] = $id;
            }
            $items[$id] = ['heading' => $label[2], 'citation' => $citation[1]];
        }
        return ['title' => $title[1], 'branches' => $branches, 'items' => $items];
    }

    /** The released document keeps the author's selected language even when the site uses a different locale. */
    public static function labels(string $language): array {
        return match ($language) {
            'fa' => [
                'branch' => 'شاخه', 'maphint' => 'برای مرور، شاخه‌ها را ببندید و جزئیات هر شاخه را به یاد بیاورید.',
                'goal' => 'هدف یادگیری', 'question' => 'خودآزمایی', 'answer' => 'نمایش پاسخ',
                'explain' => 'مرور توضیح', 'source' => 'مشاهدهٔ شاهد', 'open' => 'رفتن به منبع در مودل',
                'back' => 'بازگشت به تمرین', 'hint' => 'ابتدا پاسخ را به یاد بیاورید و سپس آن را بررسی کنید.',
            ],
            'ar' => [
                'branch' => 'فرع', 'maphint' => 'أغلق الفروع وحاول تذكّر تفاصيل كل فرع قبل فتحه.',
                'goal' => 'هدف التعلم', 'question' => 'اختبر نفسك', 'answer' => 'إظهار الإجابة',
                'explain' => 'مراجعة الشرح', 'source' => 'عرض المقتطف', 'open' => 'فتح المصدر في مودل',
                'back' => 'العودة إلى التمرين', 'hint' => 'حاول تذكر الإجابة قبل عرضها.',
            ],
            default => [
                'branch' => 'Branch', 'maphint' => 'Close the branches and try to recall the details before reopening each one.',
                'goal' => 'Learning goal', 'question' => 'Check your understanding', 'answer' => 'Show answer',
                'explain' => 'Review explanation', 'source' => 'View excerpt', 'open' => 'Open source in Moodle',
                'back' => 'Back to practice', 'hint' => 'Try to recall your answer before checking it.',
            ],
        };
    }

    public static function url(int $cmid, int $item, string $language): \moodle_url {
        return new \moodle_url('/local/aiquizgen/study_reference.php', ['id' => $cmid, 'item' => $item, 'language' => $language]);
    }

    /** Escape all generated text. Only Moodle constructs links, controls and markup. */
    public static function html(array $study, int $cmid, string $language, bool $evidence): string {
        $labels = self::labels($language);
        $dir = in_array($language, ['ar', 'fa'], true) ? 'rtl' : 'ltr';
        $html = '<div dir="' . $dir . '" lang="' . s($language) . '" style="text-align:start;overflow-wrap:anywhere;line-height:1.9">';
        if (isset($study['branches'])) {
            return $html . self::map_html($study, $cmid, $language, $evidence, $labels) . '</div>';
        }
        $guide = $study['goal'] !== null;
        $reflection = !empty($study['reflection']);
        if ($reflection) {
            $labels['answer'] = match ($language) {
                'fa' => 'نمایش راهنما',
                'ar' => 'إظهار التلميح',
                default => 'Show hint',
            };
        }
        $html .= '<h3 dir="auto">' . s($study['title']) . '</h3>';
        $html .= $guide ? '<div class="alert alert-info"><strong>' . $labels['goal'] . '</strong><div dir="auto">'
            . s($study['goal']) . '</div></div>' : ($reflection ? '' : '<p class="text-muted">' . $labels['hint'] . '</p>');
        foreach ($study['items'] as $index => $item) {
            $html .= '<div class="card mb-3" id="practice-' . $index . '" style="scroll-margin-top:6rem"><div class="card-body">';
            $html .= '<h4 class="h5 mb-2" style="line-height:1.8"><span class="badge bg-primary text-white me-1">' . $index . '</span> <bdi>'
                . s($item['heading']) . '</bdi></h4>';
            if ($guide) {
                $html .= '<strong>' . $labels['question'] . '</strong><p dir="auto">' . s($item['detail']) . '</p>';
            }
            $html .= '<details><summary class="text-primary py-2" style="cursor:pointer;width:fit-content">'
                . $labels[$guide ? 'explain' : 'answer'] . '</summary><div class="border-top pt-3">';
            if (!$guide && !$reflection) {
                $html .= '<p dir="auto"><strong>' . s($item['detail']) . '</strong></p>';
            }
            $html .= '<p dir="auto">' . s($item['explanation']) . '</p>';
            if ($evidence) {
                $html .= \html_writer::link(self::url($cmid, $index, $language), $labels['source'],
                    ['class' => 'btn btn-outline-primary btn-sm']);
            }
            $html .= '</div></details></div></div>';
        }
        return $html . '</div>';
    }

    /** Native disclosures also work with JavaScript disabled. No excerpts are copied into the Page. */
    private static function map_html(array $study, int $cmid, string $language, bool $evidence, array $labels): string {
        $colors = ['#1556ad', '#08776e', '#7447a8', '#98461d'];
        $link = static function(int $id) use ($cmid, $language, $evidence, $labels): string {
            if (!$evidence) {
                return '';
            }
            return \html_writer::link(self::url($cmid, $id, $language), $labels['source'],
                ['class' => 'small d-block', 'style' => 'width:fit-content;text-decoration:underline;text-underline-offset:.2em',
                    'aria-label' => $labels['source'] . ' ' . $id]);
        };
        $html = '<p class="small text-muted mb-3">' . $labels['maphint'] . '</p>';
        $html .= '<h3 class="h5 mb-0 rounded px-4 py-3" style="background:#154d93;color:white;width:fit-content">'
            . '<bdi>' . s($study['title']) . '</bdi></h3>';
        $html .= '<div style="border-inline-start:2px solid #aec9ec;margin-inline-start:1.25rem">';
        $number = 0;
        foreach ($study['branches'] as $parent => $children) {
            $color = $colors[$number++ % count($colors)];
            $heading = '<bdi>' . s($study['items'][$parent]['heading']) . '</bdi>';
            $html .= '<div class="d-flex pt-3"><span aria-hidden="true" style="margin-top:1.55rem;'
                . 'border-top:2px solid #aec9ec;flex:0 0 1.15rem"></span>';
            $html .= '<details open id="practice-' . $parent . '" style="min-width:0;flex:1;scroll-margin-top:6rem">';
            $html .= '<summary class="rounded py-2 px-3" style="cursor:pointer;font-weight:600;background:' . $color
                . ';color:white">' . ($children ? $heading : $labels['branch'] . ' ' . $number) . '</summary>';
            if (!$children || $evidence) {
                $html .= '<div class="px-3 py-1">' . ($children ? '' : $heading . ' ') . $link($parent) . '</div>';
            }
            if ($children) {
                $html .= '<ul class="list-unstyled mb-0 p-0" style="margin-inline-start:.85rem;border-inline-start:2px solid '
                    . $color . '">';
                foreach ($children as $id) {
                    $html .= '<li class="d-flex pt-2" id="practice-' . $id . '" style="scroll-margin-top:6rem">'
                        . '<span aria-hidden="true" style="margin-top:1.4rem;flex:0 0 .85rem;border-top:2px solid ' . $color . '"></span>'
                        . '<div class="rounded py-2 px-3" style="min-width:0;flex:1;background:' . $color . '0e">'
                        . '<bdi>' . s($study['items'][$id]['heading']) . '</bdi> ' . $link($id) . '</div></li>';
                }
                $html .= '</ul>';
            }
            $html .= '</details></div>';
        }
        return $html . '</div>';
    }
}
