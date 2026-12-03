<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

if (!is_file(__DIR__ . '/../../classes/quiz_draft.php')) {
    fwrite(STDERR, "Moodle cannot validate the source-grounded quiz candidate.\n");
    exit(1);
}

// Only the Moodle exception dependency is doubled. This fixture uses no site, database or provider.
final class moodle_exception extends RuntimeException {
    public function __construct(public readonly string $errorcode, public readonly string $module) {
        parent::__construct($errorcode);
    }
}

require __DIR__ . '/../../classes/quiz_draft.php';

use local_rayeshcore\quiz_draft;

$quote = 'The condition is x < y and y > 0.';
$source = "Synthetic practice notes\n" . $quote . "\nRate: Change over time.\nMass: Amount of matter.";
$fingerprint = hash('sha256', $source);
$configuration = [
    'count' => 6,
    'types' => ['multichoice', 'truefalse', 'shortanswer', 'essay', 'match', 'ordering'],
    'language' => 'en',
    'objective' => 'Explain the source concepts.',
];
$common = [
    'name' => 'Practice question',
    'questiontext' => $quote,
    'mark' => 1.5,
    'defaultmark' => 1.5,
    'generalfeedback' => '',
    'evidence' => ['sourceRevisionId' => 21, 'quote' => $quote],
];
$questions = [
    ['qtype' => 'multichoice', 'answers' => [
        ['text' => 'x < y', 'iscorrect' => true, 'feedback' => 'Correct.'],
        ['text' => 'x > y', 'iscorrect' => false, 'feedback' => ''],
    ]],
    ['qtype' => 'truefalse', 'correctanswer' => true, 'feedbacktrue' => 'Correct.', 'feedbackfalse' => ''],
    ['qtype' => 'shortanswer', 'acceptedanswers' => ['rate']],
    ['qtype' => 'essay', 'rubric' => 'Explain the condition and support it with the source.'],
    ['qtype' => 'match', 'pairs' => [
        ['question' => 'Rate', 'answer' => 'Change over time'],
        ['question' => 'Mass', 'answer' => 'Amount of matter'],
        ['question' => 'Force', 'answer' => 'A push or pull'],
    ]],
    ['qtype' => 'ordering', 'items' => ['First measurement', 'Second measurement', 'Compare them']],
];
$result = [
    'kind' => 'quiz_draft',
    'sourceRevisionId' => 21,
    'fingerprint' => $fingerprint,
    'language' => 'en',
    'coverage' => ['processedBytes' => strlen($source) - 5, 'totalBytes' => strlen($source)],
    'questions' => array_map(static fn(array $question): array => $common + $question, $questions),
];

$validated = quiz_draft::validate($result, 21, $fingerprint, $source, $configuration);
if (array_column($validated['questions'], 'qtype') !== $configuration['types']
        || $validated['questions'][0]['questiontext'] !== $quote
        || $validated['questions'][0]['evidence'] !== $common['evidence']
        || $validated['coverage'] !== $result['coverage']) {
    throw new RuntimeException('Candidate validation changed valid types, literal text, exact evidence, or partial coverage.');
}

$assert_invalid = static function (array $candidate, string $test) use ($fingerprint, $source, $configuration): void {
    try {
        quiz_draft::validate($candidate, 21, $fingerprint, $source, $configuration);
    } catch (moodle_exception $exception) {
        if ($exception->errorcode === 'artifactinvalid' && $exception->module === 'local_rayeshcore') {
            return;
        }
        throw $exception;
    }
    throw new RuntimeException("Accepted invalid candidate: $test.");
};

$invalid = $result;
$invalid['questions'][0]['evidence']['quote'] = 'A passage missing from the source.';
$assert_invalid($invalid, 'fabricated source quote');
$invalid = $result;
$invalid['questions'][0]['evidence']['sourceRevisionId'] = 22;
$assert_invalid($invalid, 'foreign source revision');
$invalid = $result;
$invalid['fingerprint'] = str_repeat('0', 64);
$assert_invalid($invalid, 'stale source fingerprint');
$invalid = $result;
$invalid['coverage']['totalBytes']++;
$assert_invalid($invalid, 'inconsistent source byte count');
$invalid = $result;
array_pop($invalid['questions']);
$assert_invalid($invalid, 'shortfall against requested count');
$invalid = $result;
$invalid['questions'][5] = $invalid['questions'][4];
$assert_invalid($invalid, 'missing a requested type');
$invalid = $result;
$invalid['questions'][0]['answers'][1]['iscorrect'] = true;
$assert_invalid($invalid, 'multiple correct answers on a single-choice question');
$invalid = $result;
$invalid['questions'][1]['mark'] = INF;
$assert_invalid($invalid, 'nonfinite mark');
$invalid = $result;
$invalid['questions'][2]['acceptedanswers'] = [];
$assert_invalid($invalid, 'empty short-answer choices');
$invalid = $result;
$invalid['questions'][3]['rubric'] = '<script>alert(1)</script>';
$assert_invalid($invalid, 'active markup in a teacher-facing field');
$invalid = $result;
$invalid['questions'][4]['pairs'][1]['question'] = $invalid['questions'][4]['pairs'][0]['question'];
$assert_invalid($invalid, 'ambiguous repeated match prompt');
$invalid = $result;
$invalid['questions'][5]['items'] = ['First measurement', 'First measurement', 'Compare them'];
$assert_invalid($invalid, 'duplicate ordering steps');

echo "Source-grounded quiz candidate fixture passed.\n";
