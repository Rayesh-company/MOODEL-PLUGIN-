<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

// Run from the command line with the Moodle config.php path. No database writes.
if (PHP_SAPI !== 'cli' || $argc !== 2) {
    exit(1);
}
define('CLI_SCRIPT', true);
require $argv[1];

use local_aiquizgen\moodle_plus_study;

function check_study_page(bool $passed, string $message): void {
    if (!$passed) {
        throw new RuntimeException($message);
    }
}

$cards = [
    'transformationId' => 'transformation:moodle_flashcards',
    'text' => "# آب\n\n## 〔1〕 سؤال\n\n**پاسخ**\n\nتوضیح <em>literal</em>\n\n> private.txt · ¶ 1 · original passage",
];
$guide = [
    'transformationId' => 'transformation:moodle_study_guide',
    'text' => "# عنوان\r\n\r\n> هدف\r\n\r\n## 〔1〕 مفهوم\r\n\r\nتوضیح\r\n\r\n> private.txt · ¶ 1 · original passage\r\n\r\n**پرسش**",
];
$reflection = [
    'title' => 'Reflection Questions',
    'transformationId' => 'transformation:reflections',
    'text' => "# آب\n\n## 〔1〕 چرا؟\n\n> مقایسه کنید <em>literal</em>\n\n〔1〕 private.txt · ¶ 1 · original passage",
];
$practice = moodle_plus_study::parse($reflection);
check_study_page($practice !== null && $practice['reflection'], 'Expected reflection hints');
$practicehtml = moodle_plus_study::html($practice, 73, 'fa', false);
check_study_page(str_contains($practicehtml, 'نمایش راهنما') && str_contains($practicehtml, '<details>'),
    'Reflection hints must be collapsed initially');
check_study_page(!str_contains($practicehtml, 'private.txt') && !str_contains($practicehtml, '<em>'),
    'Reflection leaked evidence or markup');
check_study_page(!moodle_plus_study::supports(['text' => 'Legacy questions'] + $reflection), 'Keep old File exports');
foreach ([$cards, $guide] as $input) {
    $study = moodle_plus_study::parse($input);
    check_study_page($study !== null && count($study['items']) === 1, 'Expected one complete item');
    $unshared = moodle_plus_study::html($study, 73, 'fa', false);
    check_study_page(!str_contains($unshared, 'study_reference.php'), 'References default to private');
    $shared = moodle_plus_study::html($study, 73, 'fa', true);
    check_study_page(str_contains($shared, moodle_plus_study::url(73, 1, 'fa')->out()), 'Incorrect reference');
    foreach ([$shared, $unshared] as $html) {
        check_study_page(!str_contains($html, 'private.txt') && !str_contains($html, 'original passage'), 'Leaked evidence');
        check_study_page(str_contains($html, 'dir="rtl"') && str_contains($html, '<details><summary'), 'Missing disclosure');
        check_study_page(!str_contains($html, '<em>'), 'Content must remain text');
    }
    $incomplete = $input;
    $incomplete['text'] .= "\n\n## 〔2〕 Unfinished";
    check_study_page(moodle_plus_study::parse($incomplete) === null, 'Incomplete result was accepted');
    $mismatch = $input;
    $mismatch['transformationId'] = 'transformation:custom';
    check_study_page(moodle_plus_study::parse($mismatch) === null, 'Custom result was treated as a Page');
}
$map = [
    'transformationId' => 'transformation:moodle_mind_map',
    'text' => "# سنگ‌ها\n\n- آذرین 〔1〕\n  - <em>گرانیت</em> 〔2〕\n- رسوبی 〔3〕\n\n"
        . "〔1〕 private.pdf · Page 1 · first\n〔2〕 private.pdf · Page 2 · second\n〔3〕 private.pdf · Page 3 · third",
];
$tree = moodle_plus_study::parse($map);
$formula = $tree;
$formula['items'][2]['heading'] = 'اندازه $$m=n-(k-1)$$';
$mathhtml = moodle_plus_study::html($formula, 73, 'fa', true);
check_study_page(substr_count($mathhtml, '$$m=n-(k-1)$$') === 1, 'Formula must appear only in the heading');
check_study_page(str_contains($mathhtml, 'aria-label="مشاهدهٔ شاهد 2"'), 'Expected a numbered link label');
check_study_page($tree['branches'] === [1 => [2], 3 => []], 'Incorrect point hierarchy');
check_study_page($tree['items'][2]['citation'] === 'private.pdf · Page 2 · second', 'Child mapped to wrong excerpt');
$hidden = moodle_plus_study::html($tree, 73, 'ar', false);
$shared = moodle_plus_study::html($tree, 73, 'fa', true);
check_study_page(!str_contains($hidden, 'study_reference.php'), 'Map ignored teacher choice');
check_study_page(substr_count($shared, '<details open') === 2, 'Expected one control per branch, including a leaf');
foreach ([1, 2, 3] as $id) {
    check_study_page(str_contains($shared, 'id="practice-' . $id . '"'), 'Missing return anchor');
    check_study_page(str_contains($shared, moodle_plus_study::url(73, $id, 'fa')->out()), 'Missing map evidence link');
}
foreach ([$hidden, $shared] as $html) {
    check_study_page(!str_contains($html, 'private.pdf') && !str_contains($html, '<em>'), 'Raw evidence or label leaked');
    check_study_page(str_contains($html, 'dir="rtl"') && str_contains($html, 'گرانیت'), 'Missing RTL child');
}
foreach ([
    str_replace('- آذرین', '  - آذرین', $map['text']),
    str_replace('〔2〕 private', '〔3〕 private', $map['text']),
    str_replace('رسوبی 〔3〕', 'رسوبی 〔2〕', $map['text']),
    str_replace('  - <em>', '    - <em>', $map['text']),
    $map['text'] . "\n〔4〕 extra",
    "# Topic\n\n- Empty 〔1〕\n\n〔1〕 ",
] as $invalid) {
    check_study_page(moodle_plus_study::parse(['text' => $invalid] + $map) === null, 'Invalid map was accepted');
}
echo "Verified cards, guides, map structure, private excerpts, optional references, RTL and escaped output.\n";
