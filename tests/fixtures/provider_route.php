<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace {
    if (PHP_SAPI !== 'cli') {
        exit(1);
    }

    define('MOODLE_INTERNAL', true);

    class moodle_exception extends \Exception {
        public function __construct(public string $errorcode, string $component, string $link = '', mixed $detail = null) {
            parent::__construct($errorcode . ($detail === null ? '' : ' ' . $detail));
        }
    }

    function get_config(string $component, string $key): mixed {
        return $GLOBALS['provider_config'][$key] ?? false;
    }

    function expect_failure(callable $generate, string $code): string {
        try {
            $generate();
        } catch (moodle_exception $exception) {
            if (!str_starts_with($exception->getMessage(), $code)) {
                throw new RuntimeException("Expected provider outcome $code.");
            }
            return $exception->getMessage();
        }
        throw new RuntimeException("Expected provider outcome $code, but generation succeeded.");
    }

    function check(bool $condition, string $message): void {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }
}

namespace local_aiquizgen {
    function curl_init(): never {
        throw new \RuntimeException('A raw cURL request was attempted through the legacy provider path.');
    }
}

namespace Psr\Http\Message {
    interface StreamInterface {
        public function read(int $length): string;
        public function eof(): bool;
        public function close(): void;
    }
}

namespace core {
    class http_client {
        public function post(string $url, array $options): object {
            $GLOBALS['provider_requests'][] = ['url' => $url, 'options' => $options];
            if (!empty($GLOBALS['provider_queue'])) {
                $GLOBALS['provider_body'] = array_shift($GLOBALS['provider_queue']);
            }
            return new class {
                public function getStatusCode(): int {
                    return $GLOBALS['provider_status'];
                }

                public function getBody(): object {
                    return new class implements \Psr\Http\Message\StreamInterface {
                        private int $position = 0;

                        public function read(int $length): string {
                            $part = substr($GLOBALS['provider_body'], $this->position, $length);
                            $this->position += strlen($part);
                            return $part;
                        }

                        public function eof(): bool {
                            return $this->position === strlen($GLOBALS['provider_body']);
                        }

                        public function close(): void {
                        }
                    };
                }
            };
        }
    }

}

namespace core_ai\aiactions {
    class generate_text {
        public function __construct(int $contextid, int $userid, string $prompttext) {
            throw new \RuntimeException('A generation request reached the native Moodle AI action.');
        }
    }
}

namespace {
    require __DIR__ . '/../../classes/ai_service.php';
    require __DIR__ . '/../../classes/assistant_clarification.php';

    $provider_config = [];
    $provider_requests = [];
    $provider_status = 200;
    $provider_body = '{"choices":[{"message":{"content":"{\"questions\":[{\"name\":\"fixture\"}]}"}}]}';
    $generate = static fn() => \local_aiquizgen\ai_service::execute_generation([], 'Synthetic input');
    $workflowpayload = ['courseId' => 1, 'teacherId' => 2, 'resourceTexts' => ['Synthetic input']];
    $generateworkflow = static fn() => \local_aiquizgen\ai_service::execute_generation($workflowpayload, 'Synthetic input');

    expect_failure($generate, 'ai_route_unconfigured');
    $provider_config = ['ai_engine' => 'avalai', 'avalai_endpoint' => 'https://provider.invalid/v1'];
    expect_failure($generate, 'ai_route_unconfigured');
    check($provider_requests === [], 'Unavailable routes must make no provider request.');
    $provider_config['avalai_api_key'] = 'synthetic-credential';
    $provider_config['avalai_endpoint'] = 'https://ignored.invalid/v1';
    check($generate() === [['name' => 'fixture']], 'The configured AvalAI route should return decoded questions.');
    $request = $provider_requests[0];
    check($request['url'] === 'https://api.avalai.ir/v1/chat/completions', 'Use the fixed AvalAI endpoint.');
    check($request['options']['verify'] === true, 'TLS certificate verification should be explicit.');
    check($request['options']['allow_redirects'] === false, 'Provider redirects should be disabled.');
    check($request['options']['read_timeout'] > 0, 'Streaming reads should have a deadline.');
    check($request['options']['headers']['Authorization'] === 'Bearer synthetic-credential', 'Use the configured credential.');

    $generatequiz = static fn() => \local_aiquizgen\ai_service::execute_generation(['questionCount' => 10], 'Quiz input');
    $provider_body = '{"choices":[{"finish_reason":"length","message":{"content":"{\"questions\":["}}]}';
    expect_failure($generatequiz, 'ai_quiz_response_truncated');
    $quizrequest = json_decode(end($provider_requests)['options']['body'], true, flags: JSON_THROW_ON_ERROR);
    check($quizrequest['max_tokens'] >= 7680, 'A ten-question quiz needs more output room than single-question editing.');
    check($quizrequest['response_format'] === ['type' => 'json_object'], 'Ask the provider for JSON responses.');

    $provider_config['mastra_endpoint'] = 'https://workflow.invalid/generate';
    $provider_config['mastra_api_key'] = 'synthetic-workflow-credential';
    $provider_status = 401;
    $provider_body = 'sensitive-response-marker';
    $failure = expect_failure($generate, 'avalai_api_error');
    check(!str_contains($failure, $provider_body), 'Provider errors must omit response bodies.');
    check(count($provider_requests) === 3, 'Terminal provider failures must make one request.');

    $provider_status = 200;
    $failure = expect_failure($generate, 'json_parse_error');
    check(!str_contains($failure, $provider_body), 'Parse errors must omit generated content.');
    check(str_contains($failure, end($provider_requests)['options']['headers']['X-Request-ID']),
        'Invalid HTTP response bodies must preserve request correlation.');
    $provider_body = '{"choices":[{"message":{"content":"sensitive response"}}]}';
    $failure = expect_failure($generate, 'json_parse_error');
    check(!str_contains($failure, 'sensitive response'), 'Nested response errors must omit generated content.');
    check(str_contains($failure, end($provider_requests)['options']['headers']['X-Request-ID']),
        'Invalid AvalAI result content must preserve request correlation.');
    $provider_body = str_repeat('x', 4194305);
    expect_failure($generate, 'json_parse_error');
    $large = str_repeat('x', 4194305);
    $requestcount = count($provider_requests);
    expect_failure(static fn() => \local_aiquizgen\ai_service::execute_generation([], $large), 'ai_request_invalid');
    check(count($provider_requests) === $requestcount, 'Oversize submissions must stay local.');

    require __DIR__ . '/../../plugins/local/rayeshcore/classes/avalai_embeddings.php';
    $provider_body = json_encode(['embeddings' => [['values' => array_fill(0, 256, 1)]]]);
    $vectors = \local_rayeshcore\avalai_embeddings::vectors(['test'], 'RETRIEVAL_QUERY');
    check($vectors[0][0] === 0.0625, 'Normalize the provider vector.');
    $request = end($provider_requests);
    check($request['url'] === 'https://api.avalai.ir/v1beta/models/gemini-embedding-001:batchEmbedContents',
        'Use native AvalAI embeddings.');
    check(json_decode($request['options']['body'], true)['requests'][0]['taskType'] === 'RETRIEVAL_QUERY',
        'Preserve the retrieval task.');
    $provider_body = '{"embeddings":[]}';
    expect_failure(static fn() => \local_rayeshcore\avalai_embeddings::vectors(['sample'], 'RETRIEVAL_DOCUMENT'),
        'processingunavailable');

    $provider_body = json_encode(['choices' => [['finish_reason' => 'stop',
        'message' => ['content' => json_encode(['supported' => true, 'answer' => 'A grounded answer [1].'])]]]]);
    $chat = static fn() => \local_aiquizgen\ai_service::answer_chat('Question', 'explain', [['text' => 'Evidence']]);
    check($chat() === 'A grounded answer [1].', 'Return the generated teaching response.');
    $payload = json_decode(end($provider_requests)['options']['body'], true);
    check($payload['model'] === 'gpt-6-luna', 'Chat must use Luna independently of the quiz model.');
    check($payload['messages'][0]['role'] === 'system', 'Keep the grounding policy separate from source input.');
    $provider_body = json_encode(['choices' => [['finish_reason' => 'length',
        'message' => ['content' => json_encode(['supported' => true, 'answer' => 'Incomplete'])]]]]);
    expect_failure($chat, 'json_parse_error');
    $provider_body = json_encode(['choices' => [['finish_reason' => 'stop',
        'message' => ['content' => json_encode(['supported' => false, 'answer' => ''])]]]]);
    check($chat() === null, 'Abstain when evidence is insufficient.');

    $teaching = static fn() => \local_aiquizgen\ai_service::answer_chat('Question', 'explain', [['text' => 'Evidence']], true);
    $provider_body = json_encode(['choices' => [['finish_reason' => 'stop',
        'message' => ['content' => json_encode(['supported' => false, 'answer' => '',
            'general' => 'A general explanation.', 'clarification' => 'Which property?'])]]]]);
    check($teaching() === ['answer' => '', 'general' => 'A general explanation.', 'clarification' => 'details'],
        'Use the general clarification option for free-form provider content.');
    $provider_body = json_encode(['choices' => [['finish_reason' => 'stop',
        'message' => ['content' => json_encode(['supported' => true, 'answer' => 'Invalid source [9].',
            'general' => '', 'clarification' => ''])]]]]);
    expect_failure($teaching, 'json_parse_error');

    $completion = static fn(array $data) => json_encode(['choices' => [['finish_reason' => 'stop',
        'message' => ['content' => json_encode($data)]]]]);
    $provider_body = $completion(['supported' => false, 'answer' => '', 'general' => '', 'clarification' => 'comparison']);
    $requestcount = count($provider_requests);
    check($teaching()['clarification'] === 'comparison' && count($provider_requests) === $requestcount + 1,
        'Keep an allowed clarification option without requesting verification.');
    foreach (['supported', 'unsupported', 'uncertain'] as $verdict) {
        $provider_queue = [
            $completion(['supported' => true, 'answer' => 'A course claim [1].', 'general' => '', 'clarification' => '']),
            $completion(['verdicts' => [['id' => 0, 'verdict' => $verdict]]]),
        ];
        if ($verdict === 'supported') {
            check($teaching()['answer'] === 'A course claim [1].', 'Release a verified course answer.');
            $verification = end($provider_requests);
            $generation = $provider_requests[count($provider_requests) - 2];
            check($verification['options']['timeout'] <= $generation['options']['timeout'], 'Share one answer deadline.');
        } else {
            expect_failure($teaching, 'json_parse_error');
        }
        check(!$provider_queue, 'Consume exactly generation and verification responses.');
    }
    $provider_body = json_encode(['choices' => [['finish_reason' => 'stop',
        'message' => ['content' => json_encode(['supported' => false, 'answer' => '',
            'general' => 'Pretended evidence [1].', 'clarification' => ''])]]]]);
    expect_failure($teaching, 'json_parse_error');

    foreach ([
        ['supported' => true, 'answer' => 'A course claim [1] [1۲].', 'general' => '', 'clarification' => ''],
        ['supported' => false, 'answer' => '', 'general' => 'A general explanation [۱].', 'clarification' => ''],
        ['supported' => false, 'answer' => '', 'general' => '', 'clarification' => 'Which property [١]?'],
    ] as $localizedmarker) {
        $provider_body = $completion($localizedmarker);
        $requestcount = count($provider_requests);
        expect_failure($teaching, 'json_parse_error');
        check(count($provider_requests) === $requestcount + 1, 'Reject invalid localized markers before verification.');
    }

    $requestcount = count($provider_requests);
    $provider_body = $completion(['supported' => true, 'answer' => 'A course claim [1].',
        'general' => '', 'clarification' => '']);
    $checks = 0;
    $authorize = static function () use (&$checks): void {
        if (++$checks === 2) {
            throw new \moodle_exception('fixture_scope_changed', 'local_aiquizgen');
        }
    };
    expect_failure(static fn() => \local_aiquizgen\ai_service::answer_chat('Question', 'explain',
        [['text' => 'Evidence']], true, $authorize), 'fixture_scope_changed');
    check($checks === 2 && count($provider_requests) === $requestcount + 1,
        'Recheck authorization before sending evidence to the verifier.');

    $requestcount = count($provider_requests);
    $denyembedding = static function (): never {
        throw new \moodle_exception('fixture_scope_changed', 'local_aiquizgen');
    };
    expect_failure(static fn() => \local_rayeshcore\avalai_embeddings::vectors(['Evidence'], 'RETRIEVAL_DOCUMENT',
        $denyembedding), 'fixture_scope_changed');
    check(count($provider_requests) === $requestcount, 'A denied document batch must never reach transport.');

    $provider_config = ['ai_engine' => 'mastra_hybrid', 'mastra_api_key' => 'synthetic'];
    $requestcount = count($provider_requests);
    expect_failure($generateworkflow, 'ai_route_unconfigured');
    check(count($provider_requests) === $requestcount, 'Legacy provider settings cannot dispatch requests.');

    echo "Provider route fixture passed.\n";
}
