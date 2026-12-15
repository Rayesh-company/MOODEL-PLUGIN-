<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

// Standalone policy checks. No Moodle database writes.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once(__DIR__ . '/../plugins/mod/mpassistant/classes/assistant.php');
require_once(__DIR__ . '/../classes/moodle_plus_outputs.php');
require_once(__DIR__ . '/../plugins/mod/mpassistant/classes/conversation_history.php');
require_once(__DIR__ . '/../plugins/mod/mpassistant/classes/feedback.php');
require_once(__DIR__ . '/../plugins/mod/mpassistant/classes/usage.php');
require_once(__DIR__ . '/../plugins/mod/mpassistant/classes/retention.php');

use mod_mpassistant\assistant;
use mod_mpassistant\conversation_history;
use mod_mpassistant\feedback;
use mod_mpassistant\usage;
use mod_mpassistant\retention;

define('DAYSECS', 86400);

final class core_text {
    public static function strlen(string $value): int {
        return mb_strlen($value, 'UTF-8');
    }
}

function assert_policy(bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected activity policy');
    }
}

$USER = (object)['id' => 101];
$DB = new class {
    public bool $attempt = false;
    public array $writes = [];
    public function record_exists_sql(string $sql, array $params): bool {
        assert_policy($params === [7, 101]);
        assert_policy(str_contains($sql, 'a.preview=0') && str_contains($sql, "'inprogress','overdue'"));
        return $this->attempt;
    }
    public function execute(string $sql, array $params): void {
        assert_policy(str_contains($sql, 'assistantid = ? AND userid = ? AND expiresat > ?'));
        $this->writes[] = $params;
    }
};
$access = ['course' => (object)['id' => 7], 'instance' => (object)['restrictactivequiz' => true]];
assert_policy(!assistant::blocked($access));
$DB->attempt = true;
assert_policy(assistant::blocked($access));
$access['instance']->restrictactivequiz = false;
assert_policy(!assistant::blocked($access));

$row = (object)['answerjson' => '{"answer":"ok","scope":{"source:a":"v1","file:1":"v2"}}',
    'question' => 'question', 'citationsjson' => '[{"key":"file:1","revision":"v2"}]'];
$scope = ['source:a' => ['revision' => 'v1'], 'file:1' => ['revision' => 'v2']];
assert_policy(conversation_history::replay($row, $scope)['answer'] === 'ok');
$expanded = ['source:a' => ['key' => 'source:a', 'revision' => 'v1'],
    'file:1' => ['key' => 'file:1', 'revision' => 'v2'], 'file:2' => ['key' => 'file:2', 'revision' => 'v3']];
$older = conversation_history::replay($row, $expanded);
$current = conversation_history::replay(conversation_history::record('new', ['answer' => 'ok', 'citations' => []],
    $expanded), $expanded);
assert_policy(conversation_history::context([$older], $expanded) === []);
assert_policy(conversation_history::context([$older, $current], $expanded) === [$current]);
assert_policy(conversation_history::context([$current + ['gapafter' => true]], $expanded) === []);
assert_policy(count(conversation_history::context(array_fill(0, 10, $current), $expanded)) === 6);
$reviewed = $expanded;
$reviewed['file:1']['reviewed'] = assistant::reviewed_passages('۱۶ | checked scan text');
assert_policy($reviewed['file:1']['reviewed'] === [['page' => 16, 'text' => 'checked scan text']]);
$reviewedrow = conversation_history::record('scan', ['answer' => 'checked', 'citations' => []], $reviewed);
assert_policy(conversation_history::replay($reviewedrow, $reviewed)['answer'] === 'checked');
assert_policy(conversation_history::replay($reviewedrow, $expanded) === null);
$reviewed['file:1']['reviewed'][0]['text'] = 'updated scan text';
assert_policy(conversation_history::replay($reviewedrow, $reviewed) === null);
unset($scope['source:a']);
assert_policy(conversation_history::replay($row, $scope) === null);
$scope['source:a'] = ['revision' => 'replaced'];
assert_policy(conversation_history::replay($row, $scope) === null);

$instance = (object) ['id' => 23, 'retentiondays' => 30];
$history = [['id' => 97]];
assert_policy(!feedback::save($instance, $history, 98, 'up', 'another turn'));
assert_policy(!feedback::save($instance, $history, 97, 'arbitrary', 'invalid choice'));
assert_policy(!feedback::save($instance, $history, 97, 'up', str_repeat('آ', 501)));
assert_policy(!$DB->writes);
assert_policy(feedback::save($instance, $history, 97, 'down', ' روشن نبود '));
assert_policy(array_slice($DB->writes[0], 0, 2) === [-1, 'روشن نبود']);
assert_policy(array_slice($DB->writes[0], 3, 3) === [97, 23, 101]);
assert_policy(feedback::save($instance, $history, 97, 'clear', ''));
assert_policy(array_slice($DB->writes[1], 0, 3) === [null, null, null]);
$counts = usage::measured([
    ['kind' => 'chat', 'input' => 130, 'output' => 14, 'prompt' => 'private sample'],
    ['kind' => 'chat', 'input' => 138, 'output' => 24],
    ['kind' => 'embedding', 'input' => null, 'output' => null],
]);
assert_policy($counts['inputtokens'] === 268 && $counts['outputtokens'] === 38 && $counts['unknowncalls'] === 1);
assert_policy(!str_contains($counts['callsjson'], 'private sample'));
assert_policy(usage::measured(null)['unknowncalls'] === null);
assert_policy(usage::measured([['kind' => 'chat', 'input' => '91', 'output' => 0]])['inputtokens'] === null);
assert_policy(usage::cutoff(400 * DAYSECS) === 35 * DAYSECS);

$zone = new DateTimeZone('America/New_York');
$now = (new DateTimeImmutable('2026-02-01 10:00:00', $zone))->getTimestamp();
$term = (new DateTimeImmutable('2026-02-28 17:00:00', $zone))->getTimestamp();
$end = retention::calculate(0, $term, '2026-04-15', 90, 30, $now, $zone);
assert_policy($end['source'] === 'course');
// Keep the wall-clock boundary when daylight saving starts within the grace period.
assert_policy($end['expiresat'] === (new DateTimeImmutable('2026-05-29 17:00:00', $zone))->getTimestamp());
$fallback = retention::calculate(0, 0, '2026-02-28', 90, 30, $now, $zone);
assert_policy($fallback['source'] === 'institution');
assert_policy($fallback['expiresat'] === (new DateTimeImmutable('2026-05-30 00:00:00', $zone))->getTimestamp());
assert_policy(retention::institution_end('2026-02-29', $zone) === null);
assert_policy(retention::calculate(0, $term, '', 90, 30, $end['expiresat'], $zone)['source'] === 'legacy');
assert_policy(retention::calculate(0, 0, '', 90, 30, $now, $zone)['expiresat'] === $now + 30 * DAYSECS);
assert_policy(retention::calculate(0, 0, '2026-02-28', 0, 30, $now, $zone)['expiresat']
    === (new DateTimeImmutable('2026-03-01 00:00:00', $zone))->getTimestamp());
echo "Verified quiz guard, history withdrawal, feedback scope, measured usage and calendar retention.\n";
