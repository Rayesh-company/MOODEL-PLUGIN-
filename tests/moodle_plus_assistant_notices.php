<?php
// Verify persisted service failures without creating a Moodle activity.
define('MOODLE_INTERNAL', true);
$plugin = $argv[1] ?? dirname(__DIR__) . '/plugins/mod/mpassistant';
require_once $plugin . '/classes/conversation_history.php';
$labels = require $plugin . '/labels.php';
foreach (['fa', 'en', 'ar'] as $language) {
    if (empty($labels[$language]['nomaterials']) || $labels[$language]['nomaterials'] === $labels[$language]['inactive']) {
        throw new RuntimeException('Missing localized notice for a new conversation without accessible materials');
    }
}
$scope = ['file:1' => ['revision' => str_repeat('c', 40)]];
foreach (['provider_quota', 'provider_unavailable', 'verified_excerpt_only', 'scan_needs_review', 'page_outside_pdf',
        'private_error'] as $notice) {
    $response = ['answer' => '', 'notice' => $notice, 'citations' => []];
    $row = \mod_mpassistant\conversation_history::record('Question', $response, $scope);
    $turn = \mod_mpassistant\conversation_history::replay($row, $scope);
    if ($turn['notice'] !== ($notice === 'private_error' ? null : $notice)) {
        throw new RuntimeException('Unexpected notice');
    }
    if ($notice !== 'private_error') {
        foreach (['fa', 'en', 'ar'] as $language) {
            $label = str_replace('_', '', $notice);
            if (empty($labels[$language][$label]) || $labels[$language][$label] === $labels[$language]['unknown']) {
                throw new RuntimeException('Missing localized notice');
            }
        }
    }
    if (\mod_mpassistant\conversation_history::replay($row, []) !== null) {
        throw new RuntimeException('Replayed an inaccessible source');
    }
}
echo "Verified notice history, access and three languages.\n";
