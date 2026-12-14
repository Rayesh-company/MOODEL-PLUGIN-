<?php
// Exercise the installed Assistant against a local Moodle database. All test writes roll back.
use mod_mpassistant\conversation_history as history;

if (PHP_SAPI !== 'cli' || $argc !== 2) {
    exit(1);
}
define('CLI_SCRIPT', true);
require $argv[1];
if (parse_url($CFG->wwwroot, PHP_URL_HOST) !== '127.0.0.1' || !$CFG->noemailever) {
    exit(2);
}
function check_history(bool $ok): void {
    if (!$ok) {
        throw new RuntimeException('Unexpected retained history result');
    }
}
$instance = $DB->get_record_sql('SELECT * FROM {mpassistant} ORDER BY id DESC LIMIT 1', [], MUST_EXIST);
\core\session\manager::set_user($DB->get_record('user', ['username' => 'student.a'], '*', MUST_EXIST));
$scope = ['file:1' => ['key' => 'file:1', 'revision' => 'v1']];
$response = ['answer' => 'answer', 'citations' => [['key' => 'file:1', 'revision' => 'v1']]];
$thread = bin2hex(random_bytes(16));
$expiry = time() + 600;
$transaction = $DB->start_delegated_transaction();
$rollback = new RuntimeException('End of fixture');
try {
    for ($i = 1; $i <= 31; $i++) {
        history::remember($instance, $thread, "Q$i", $response, $scope, $expiry);
    }
    $first = (int)$DB->get_field('mpassistant_turn', 'id', ['thread' => $thread, 'question' => 'Q1'], MUST_EXIST);
    for ($i = 0; $i < 6; $i++) {
        history::remember($instance, bin2hex(random_bytes(16)), 'Recent', $response, $scope, $expiry);
    }
    $recent = history::recent($instance, $scope);
    check_history(count($recent) === 5 && !isset($recent[$thread]));
    check_history(history::window($instance, $scope, $thread)[0]['question'] === 'Q2');
    check_history(history::window($instance, $scope, $thread, $first)[0]['question'] === 'Q1');
    check_history(history::window($instance, $scope, array_key_first($recent), $first) === []);
    check_history(history::retained($instance, $scope, $first)['thread'] === $thread);
    check_history(history::retained($instance, [], $first) === null);
    check_history(history::retained((object)['id' => 0], $scope, $first) === null);
    check_history(history::recent($instance, $scope) === $recent);
    check_history((int)$DB->get_field('mpassistant_turn', 'expiresat', ['id' => $first]) === $expiry);
    $scope['file:2'] = ['key' => 'file:2', 'revision' => 'v2'];
    history::remember($instance, $thread, 'After update', $response, $scope, $expiry);
    $window = history::window($instance, $scope, $thread);
    check_history(end($window)['changed'] && count(history::context($window, $scope)) === 1);
    $DB->set_field('mpassistant_turn', 'expiresat', time(), ['id' => $first]);
    check_history(history::retained($instance, $scope, $first) === null);
    check_history(history::window($instance, $scope, $thread, $first) === []);
    $transaction->rollback($rollback);
} catch (Throwable $e) {
    if ($e !== $rollback) {
        throw $e;
    }
}
check_history(!$DB->record_exists('mpassistant_turn', ['thread' => $thread]));
echo "Verified retained links, window boundaries, material changes, expiry and rollback.\n";
