<?php
// Regression checks for reviewable preparation, independent of a provider or database.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
class moodle_exception extends Exception {}
require_once(__DIR__ . '/../../plugins/local/rayeshcore/classes/transcript_candidate.php');
use local_rayeshcore\transcript_candidate;

foreach ([1, 200, 256, 257, 1200] as $count) {
    $segments = [];
    for ($i = 0; $i < $count; $i++) {
        $segments[] = ['startMs' => $i * 2000, 'endMs' => $i * 2000 + 1000,
            'text' => str_repeat('درس ', 100), 'language' => 'fa'];
    }
    $parts = transcript_candidate::review_parts($segments);
    $reassembled = [];
    foreach ($parts as $number => $part) {
        $range = ['startMs' => $number === 0 ? 0 : $part[0]['startMs'],
            'endMs' => isset($parts[$number + 1]) ? $parts[$number + 1][0]['startMs'] : $count * 2000];
        $validated = transcript_candidate::revise_segments(['localmedia' => true,
            'sourceRevisionId' => 1, 'fingerprint' => str_repeat('a', 64), 'durationMs' => $count * 2000,
            'requestedRange' => $range], $part);
        array_push($reassembled, ...$validated['segments']);
        // Two fields per segment and gap plus form controls must fit ordinary PHP input limits.
        if (2 * (count($part) + count($validated['coverage']['missingRanges'])) > 900) {
            throw new RuntimeException('Review form exceeds its input budget.');
        }
    }
    if ($reassembled !== $segments) {
        throw new RuntimeException('Preparation lost or changed transcript content.');
    }
}
echo "Assistant preparation regression checks passed.\n";
