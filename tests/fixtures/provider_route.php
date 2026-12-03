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
    $provider_config['avalai_api_key'] = 'synthetic-credential';
    $provider_config['avalai_endpoint'] = 'http://provider.invalid/v1';
    expect_failure($generate, 'ai_route_unconfigured');
    $provider_config['avalai_endpoint'] = 'https://name:password@provider.invalid/v1';
    expect_failure($generate, 'ai_route_unconfigured');
    check($provider_requests === [], 'Unavailable routes must make no provider request.');

    $provider_config['avalai_endpoint'] = 'https://provider.invalid/v1';
    check($generate() === [['name' => 'fixture']], 'The configured AvalAI route should return decoded questions.');
    $request = $provider_requests[0];
    check($request['url'] === 'https://provider.invalid/v1/chat/completions', 'The configured endpoint should be used.');
    check($request['options']['verify'] === true, 'TLS certificate verification should be explicit.');
    check($request['options']['allow_redirects'] === false, 'Provider redirects should be disabled.');
    check($request['options']['read_timeout'] > 0, 'Streaming reads should have a deadline.');
    check($request['options']['headers']['Authorization'] === 'Bearer synthetic-credential', 'Use the configured credential.');

    $provider_config['mastra_endpoint'] = 'https://workflow.invalid/generate';
    $provider_config['mastra_api_key'] = 'synthetic-workflow-credential';
    $provider_status = 401;
    $provider_body = 'sensitive-response-marker';
    $failure = expect_failure($generate, 'avalai_api_error');
    check(!str_contains($failure, $provider_body), 'Provider errors must omit response bodies.');
    check(count($provider_requests) === 2, 'Terminal provider failures must make one request.');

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

    $provider_config = ['ai_engine' => 'mastra_hybrid', 'mastra_endpoint' => 'https://workflow.invalid/generate'];
    expect_failure($generateworkflow, 'ai_route_unconfigured');
    $provider_config['mastra_api_key'] = 'synthetic-workflow-credential';
    $provider_body = '{"finalQuestions":[{"name":"fixture"}]}';
    $requestcount = count($provider_requests);
    expect_failure($generate, 'mastra_reprompt_unsupported');
    check(count($provider_requests) === $requestcount, 'Mastra re-prompt requests must stay local.');
    check($generateworkflow() === [['name' => 'fixture']], 'The configured Mastra route should return questions.');
    check(end($provider_requests)['url'] === 'https://workflow.invalid/generate/start', 'Use the selected workflow endpoint.');
    $provider_body = '{"unexpected":"sensitive response"}';
    $failure = expect_failure($generateworkflow, 'json_parse_error');
    check(!str_contains($failure, 'sensitive response'), 'Workflow result errors must omit generated content.');
    check(str_contains($failure, end($provider_requests)['options']['headers']['X-Request-ID']),
        'Invalid Mastra result shapes must preserve request correlation.');
    $provider_status = 500;
    expect_failure($generateworkflow, 'mastra_http_error');

    $provider_config = ['ai_engine' => 'moodle_ai'];
    $requestcount = count($provider_requests);
    expect_failure($generate, 'ai_moodle_disabled');
    check(count($provider_requests) === $requestcount,
        'Legacy Moodle AI configuration must fail before dispatch or fallback.');

    echo "Provider route fixture passed.\n";
}
