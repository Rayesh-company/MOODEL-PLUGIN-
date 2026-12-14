<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use aiprovider_ollama\provider;
use core\di;
use core\http_client;
use core_ai\aiactions\generate_text;
use core_ai\manager;
use core_ai\privacy\provider as ai_privacy_provider;
use core_privacy\local\request\approved_contextlist;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('CLI_SCRIPT', true);
require getcwd() . '/config.php';
require_once($CFG->dirroot . '/course/lib.php');

if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-origin-fixture'
        || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD') || $DB->count_records('ai_providers') !== 0) {
    throw new RuntimeException('Run this fixture only in a dedicated qualification copy with no configured AI providers.');
}

$assert = static function (bool $valid, string $message): void {
    if (!$valid) {
        throw new RuntimeException($message);
    }
};

$success = static fn(string $model, string $text): Response => new Response(200, [], json_encode([
    'model' => $model, 'response' => $text, 'done_reason' => 'stop', 'prompt_eval_count' => 3, 'eval_count' => 4,
], JSON_THROW_ON_ERROR));
$failure = static fn(string $message): Response => new Response(400, [], json_encode(['error' => $message], JSON_THROW_ON_ERROR));
$requests = [];
$debug = $CFG->debug;
$previousorder = get_config('core_ai', 'provider_order');
$previousclient = di::get(http_client::class);
$mock = new MockHandler([
    $success('primary-model', 'synthetic primary content'),
    $failure('synthetic minimal diagnostic'),
    $success('fallback-model', 'synthetic fallback content'),
    $failure('synthetic detailed primary diagnostic'),
    $failure('synthetic detailed fallback diagnostic'),
]);
$http = HandlerStack::create($mock);
$http->push(Middleware::history($requests));
$manager = di::get(manager::class);
$admin = get_admin();
\core\session\manager::set_user($admin);
$generator = \core\test\testing_util::get_data_generator();
$user = $generator->create_user();
$course = $generator->create_course();
$context = context_course::instance($course->id);
$providers = [];

try {
    di::set(http_client::class, new http_client(['handler' => $http]));
    foreach (['primary', 'fallback'] as $name) {
        $providers[] = $manager->create_provider_instance(
            classname: provider::class,
            name: "Synthetic $name",
            enabled: true,
            config: ['endpoint' => "http://$name.invalid/"],
            actionconfig: [generate_text::class => [
                'enabled' => true,
                'settings' => ['model' => "$name-model", 'systeminstruction' => ''],
            ]],
        );
    }
    $generate = static fn(string $text) => $manager->process_action(new generate_text($context->id, $user->id, $text));
    $CFG->debug = DEBUG_NONE;
    $first = $generate('synthetic first prompt');
    $assert($first->get_success(), 'The first enabled provider must return its scripted completion.');
    $recovered = $generate('synthetic recovered prompt');
    $assert($recovered->get_success(), 'Moodle must use the next enabled provider when the first one fails.');
    $CFG->debug = DEBUG_ALL;
    $failed = $generate('synthetic failed prompt');
    $assert(!$failed->get_success(), 'Failure across both configured providers must return an unsuccessful action.');

    $traces = array_map(static function (array $trace): array {
        $request = $trace['request'];
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        return [$request->getUri()->getHost(), $request->getUri()->getPath(), $body['model'], $body['prompt']];
    }, $requests);
    $assert($traces === [
        ['primary.invalid', '/api/generate', 'primary-model', 'synthetic first prompt'],
        ['primary.invalid', '/api/generate', 'primary-model', 'synthetic recovered prompt'],
        ['fallback.invalid', '/api/generate', 'fallback-model', 'synthetic recovered prompt'],
        ['primary.invalid', '/api/generate', 'primary-model', 'synthetic failed prompt'],
        ['fallback.invalid', '/api/generate', 'fallback-model', 'synthetic failed prompt'],
    ], 'The native action did not follow configured provider order and fallback.');

    $register = array_values($DB->get_records('ai_action_register', ['userid' => $user->id], 'id ASC'));
    $assert(count($register) === 5, 'Moodle must record each attempted provider, including failed attempts.');
    $observed = [];
    foreach ($register as $attempt) {
        $assert((int) $attempt->contextid === (int) $context->id && (int) $attempt->courseid === (int) $course->id,
            'Moodle must associate the retained action record with the acting user and course.');
        $detail = $DB->get_record('ai_action_generate_text', ['id' => $attempt->actionid], '*', MUST_EXIST);
        $observed[] = [$attempt->provider, (bool) $attempt->success, (int) $attempt->errorcode,
            $attempt->errormessage, $detail->prompt, $detail->generatedcontent];
    }
    $minimal = get_string('error:defaultmessage', 'core_ai');
    $assert($observed === [
        ['aiprovider_ollama', true, 0, '', 'synthetic first prompt', 'synthetic primary content'],
        ['aiprovider_ollama', false, 400, $minimal, 'synthetic recovered prompt', null],
        ['aiprovider_ollama', true, 0, '', 'synthetic recovered prompt', 'synthetic fallback content'],
        ['aiprovider_ollama', false, 400, 'synthetic detailed primary diagnostic', 'synthetic failed prompt', null],
        ['aiprovider_ollama', false, 400, 'synthetic detailed fallback diagnostic', 'synthetic failed prompt', null],
    ], 'Native persistence did not match the recorded prompt, completion, and diagnostic expectations.');

    ai_privacy_provider::delete_data_for_user(new approved_contextlist($user, 'core_ai', [$context->id]));
    foreach ($register as $attempt) {
        $action = $DB->get_record('ai_action_generate_text', ['id' => $attempt->actionid], '*', MUST_EXIST);
        $kept = $DB->get_record('ai_action_register', ['id' => $attempt->id], '*', MUST_EXIST);
        $assert($action->prompt === '' && $action->generatedcontent === '', 'Native user erasure must blank prompt and output.');
        $assert($kept->errormessage === $attempt->errormessage, 'The fixture expects the same retained register error text.');
    }
    echo "PASS: native provider order and fallback, success/failure storage, diagnostic levels, and privacy erasure behavior.\n";
} finally {
    $CFG->debug = $debug;
    di::set(http_client::class, $previousclient);
    $actions = $DB->get_records('ai_action_register', ['userid' => $user->id]);
    $DB->delete_records('ai_action_register', ['userid' => $user->id]);
    $DB->delete_records_list('ai_action_generate_text', 'id', array_column($actions, 'actionid'));
    foreach ($providers as $instance) {
        $manager->delete_provider_instance($instance);
    }
    if ($previousorder === false) {
        unset_config('provider_order', 'core_ai');
    } else {
        set_config('provider_order', $previousorder, 'core_ai');
    }
    delete_course($course, false);
    delete_user($user);
}
