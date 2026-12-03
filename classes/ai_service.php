<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_aiquizgen;

use context_course;

defined('MOODLE_INTERNAL') || die();

/**
 * Service to interface with Moodle core AI manager (\core_ai\manager).
 */
class ai_service {

    /** @var int Maximum size in bytes of a provider request or response. */
    private const MAX_PROVIDER_BYTES = 4194304;

    /** @var int Time budget in seconds for provider connection and response. */
    private const PROVIDER_TIMEOUT = 90;

    /** @var string Fingerprint of the retired default credential, which older sites may have saved. */
    private const RETIRED_AVALAI_KEY_SHA256 = '47a812f770f2b1b745f092fd6b707fddb0352251caa3a0d498ed1598317037db';

    /**
     * Builds the prompt instructing the LLM to output valid JSON for university questions.
     *
     * @param string $resourcetext Extracted content from course files.
     * @param string $teacherprompt Additional instructions from teacher.
     * @param int $qcount Number of questions requested.
     * @param string $difficulty Difficulty level.
     * @param array $qtypes Array of question type strings.
     * @param string $lang Language.
     * @param string $coursename Full academic course name.
     * @param string $coursesummary Course summary or syllabus.
     * @return string
     */
    public static function build_system_prompt(
        string $resourcetext,
        string $teacherprompt,
        int $qcount,
        string $difficulty,
        array $qtypes,
        string $lang = 'fa',
        string $coursename = '',
        string $coursesummary = ''
    ): string {
        $typesstr = implode(', ', $qtypes);

        $courseheader = '';
        if (!empty($coursename)) {
            $courseheader .= "ACADEMIC COURSE TITLE / SUBJECT: {$coursename}\n";
        }
        if (!empty($coursesummary)) {
            $courseheader .= "COURSE SYLLABUS & DESCRIPTION:\n{$coursesummary}\n";
        }

        $prompt = <<<PROMPT
You are an expert university professor and exam designer creating an academic examination.
Your mission is to generate exactly {$qcount} high-quality, rigorous academic exam questions for university students.

=== ACADEMIC DOMAIN & COURSE CONTEXT ===
{$courseheader}

=== STRICT PEDAGOGICAL GUARDRAIL & SUBJECT ANCHORING (CRITICAL) ===
1. PRIMARY SUBJECT ANCHOR:
   All generated questions MUST strictly test the academic subject matter of "{$coursename}" and the provided course materials.
2. PEDAGOGICAL INTENT VS. ACADEMIC SUBJECT GUARDRAIL:
   Teachers frequently provide instructions specifying the pedagogical purpose, timing, or format of the exam, such as:
   - "مخصوص پیش‌خوانی" (Pre-reading preparation / baseline diagnostic readiness check)
   - "کوییز کلاسی / آزمک" (Short classroom quiz)
   - "ارزیابی تکوینی / مستمر" (Formative continuous assessment)
   - "آزمون میان‌ترم" (Midterm exam)
   - "سنجش آغازین / ورودی" (Diagnostic readiness check before starting a lecture)
   WARNING: These pedagogical terms define the EXAM FORMAT AND DIFFICULTY LEVEL. They NEVER represent the academic subject matter!
   - Under NO circumstances should you generate questions about "methods of pre-reading", "study skills", "reading comprehension techniques", or "how to prepare for a class"!
   - If the teacher requests "پیش‌خوانی" (pre-reading), you MUST generate foundational, concept-check, or diagnostic readiness questions assessing students' grasp of core concepts, terminology, and definitions of the COURSE SUBJECT ("{$coursename}") before they attend the lecture.
3. SOURCE MATERIAL ADHERENCE:
   Extract questions, formulas, definitions, and real examples directly from the provided course excerpts.
   If excerpts are brief or supplementary, anchor strictly in the academic curriculum of "{$coursename}".

=== EXAM SPECIFICATIONS ===
TARGET AUDIENCE: University Students
DIFFICULTY LEVEL: {$difficulty}
QUESTION TYPES ALLOWED: {$typesstr}
LANGUAGE: {$lang}

=== TEACHER INSTRUCTIONS ===
{$teacherprompt}

=== COURSE MATERIAL EXCERPTS ===
{$resourcetext}

=== OUTPUT INSTRUCTION ===
You MUST output ONLY a valid JSON object matching the following specification, with no markdown code fences, no introductory remarks, and no trailing commentary.

JSON SCHEMA:
{
  "questions": [
    {
      "qtype": "multichoice",
      "name": "Short title",
      "questiontext": "Clear question text in HTML",
      "generalfeedback": "Explanation of correct answer",
      "defaultmark": 1.0,
      "answers": [
        {"text": "Option 1", "iscorrect": true, "feedback": "Why it is correct"},
        {"text": "Option 2", "iscorrect": false, "feedback": "Why it is wrong"},
        {"text": "Option 3", "iscorrect": false, "feedback": "Why it is wrong"},
        {"text": "Option 4", "iscorrect": false, "feedback": "Why it is wrong"}
      ]
    },
    {
      "qtype": "truefalse",
      "name": "Short title",
      "questiontext": "Statement in HTML",
      "correctanswer": true,
      "feedbacktrue": "Explanation if true",
      "feedbackfalse": "Explanation if false",
      "defaultmark": 1.0
    },
    {
      "qtype": "shortanswer",
      "name": "Short title",
      "questiontext": "Question requiring short term",
      "acceptedanswers": ["Term1", "Alternative"],
      "defaultmark": 1.0
    },
    {
      "qtype": "essay",
      "name": "Short title",
      "questiontext": "Analytical essay prompt",
      "rubric": "Grading criteria for the teacher",
      "defaultmark": 3.0
    },
    {
      "qtype": "match",
      "name": "Short title",
      "questiontext": "Match the following items",
      "pairs": [
        {"question": "Item 1", "answer": "Match 1"},
        {"question": "Item 2", "answer": "Match 2"}
      ],
      "defaultmark": 2.0
    },
    {
      "qtype": "ordering",
      "name": "Short title",
      "questiontext": "Order the following steps correctly",
      "items": [
        "First step in correct order",
        "Second step in correct order",
        "Third step in correct order",
        "Fourth step in correct order"
      ],
      "defaultmark": 2.0
    }
  ]
}
PROMPT;

        return $prompt;
    }

    /**
     * Dispatches generation through the configured direct provider route.
     *
     * @param array $payload
     * @param string $systemprompt
     * @return array Decoded questions array.
     */
    public static function execute_generation(array $payload, string $systemprompt): array {
        return match (get_config('local_aiquizgen', 'ai_engine')) {
            'avalai' => self::call_avalai_api($systemprompt),
            'mastra_hybrid' => self::call_mastra_workflow((string) get_config('local_aiquizgen', 'mastra_endpoint'), $payload),
            'moodle_ai' => throw new \moodle_exception('ai_moodle_disabled', 'local_aiquizgen'),
            default => throw new \moodle_exception('ai_route_unconfigured', 'local_aiquizgen'),
        };
    }

    /**
     * Executes generation via AvalAI API (OpenAI-compatible).
     *
     * @param string $systemprompt
     * @param string $model
     * @return array
     */
    public static function call_avalai_api(string $systemprompt, string $model = ''): array {
        $apikey = trim((string) get_config('local_aiquizgen', 'avalai_api_key'));
        if (hash_equals(self::RETIRED_AVALAI_KEY_SHA256, hash('sha256', $apikey))) {
            throw new \moodle_exception('ai_route_unconfigured', 'local_aiquizgen');
        }
        $endpoint = (string) get_config('local_aiquizgen', 'avalai_endpoint');
        $model = !empty($model) ? $model : (get_config('local_aiquizgen', 'avalai_model') ?: 'deepseek-v4.1-flash');

        $payload = [
            'model' => $model,
            'messages' => [
                [
                    'role' => 'user',
                    'content' => $systemprompt,
                ],
            ],
            'temperature' => 0.4,
            'max_tokens' => 4096,
        ];

        [$result, $requestid] = self::request_provider($endpoint, '/chat/completions', $apikey, $payload, 'avalai_api_error');
        $rawtext = $result['choices'][0]['message']['content'] ?? '';
        return self::parse_questions($rawtext, $requestid);
    }

    /**
     * Parses the question list in a text-based generation result.
     *
     * @param mixed $rawtext Generated content.
     * @param string $requestid Request identifier for a direct HTTP provider.
     * @return array Questions.
     */
    private static function parse_questions(mixed $rawtext, string $requestid): array {
        if (!is_string($rawtext) || strlen($rawtext) > self::MAX_PROVIDER_BYTES) {
            throw new \moodle_exception('json_parse_error', 'local_aiquizgen', '', $requestid);
        }

        // Strip reasoning tags if present (e.g., DeepSeek <think>...</think>).
        if (class_exists('\core_ai\helper')) {
            $rawtext = \core_ai\helper::strip_reasoning_tags($rawtext);
        } else {
            $rawtext = preg_replace('/<think>[\s\S]*?<\/think>/', '', $rawtext);
        }

        // Clean markdown backticks.
        $rawtext = preg_replace('/^```(?:json)?\s*/i', '', trim($rawtext));
        $rawtext = preg_replace('/\s*```$/', '', $rawtext);

        $decoded = json_decode($rawtext, true);
        if (empty($decoded['questions'])) {
            if (preg_match('/\{[\s\S]*"questions"[\s\S]*\}/', $rawtext, $matches)) {
                $decoded = json_decode($matches[0], true);
            }
        }

        $questions = $decoded['questions'] ?? null;
        if (!is_array($questions) || !array_is_list($questions) || $questions === []) {
            throw new \moodle_exception('json_parse_error', 'local_aiquizgen', '', $requestid);
        }

        return $questions;
    }

    /**
     * Executes the Mastra Agent Workflow via HTTP POST.
     *
     * @param string $endpoint
     * @param array $payload
     * @return array
     */
    public static function call_mastra_workflow(string $endpoint, array $payload): array {
        if ($payload === []) {
            throw new \moodle_exception('mastra_reprompt_unsupported', 'local_aiquizgen');
        }

        $apikey = (string) get_config('local_aiquizgen', 'mastra_api_key');
        [$result, $requestid] = self::request_provider($endpoint, '/start', $apikey, ['inputData' => $payload], 'mastra_http_error');
        $questions = $result['suspendPayload']['candidates'] ?? $result['results']['candidates'] ?? $result['finalQuestions'] ?? null;
        if (!is_array($questions) || !array_is_list($questions) || $questions === []) {
            throw new \moodle_exception('json_parse_error', 'local_aiquizgen', '', $requestid);
        }

        return $questions;
    }

    /**
     * Sends a bounded JSON request to a configured provider and returns its response.
     *
     * @param string $endpoint Administrator-configured base URL.
     * @param string $path Fixed provider action path.
     * @param string $apikey Configured bearer credential.
     * @param array $payload JSON payload.
     * @param string $errorcode Localized connection error.
     * @return array{array, string} Decoded response and request identifier.
     */
    private static function request_provider(string $endpoint, string $path, string $apikey, array $payload, string $errorcode): array {
        $endpoint = trim($endpoint);
        $apikey = trim($apikey);
        $parts = parse_url($endpoint);
        if (
            $apikey === '' || preg_match('/[\x00-\x20\x7f]/', $apikey) ||
            filter_var($endpoint, FILTER_VALIDATE_URL) === false || strtolower($parts['scheme'] ?? '') !== 'https' ||
            empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) ||
            isset($parts['query']) || isset($parts['fragment'])
        ) {
            throw new \moodle_exception('ai_route_unconfigured', 'local_aiquizgen');
        }

        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($body === false || strlen($body) > self::MAX_PROVIDER_BYTES) {
            throw new \moodle_exception('ai_request_invalid', 'local_aiquizgen');
        }

        $requestid = bin2hex(random_bytes(16));
        $deadline = hrtime(true) + self::PROVIDER_TIMEOUT * 1000000000;
        try {
            $client = new \core\http_client();
            $response = $client->post(rtrim($endpoint, '/') . $path, [
                'headers' => [
                    'Authorization' => 'Bearer ' . $apikey,
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                    'X-Request-ID' => $requestid,
                ],
                'body' => $body,
                'verify' => true,
                'allow_redirects' => false,
                'http_errors' => false,
                'connect_timeout' => 10,
                'timeout' => self::PROVIDER_TIMEOUT,
                'read_timeout' => 10,
                'stream' => true,
            ]);
        } catch (\Exception) {
            throw new \moodle_exception($errorcode, 'local_aiquizgen', '', "Request $requestid");
        }

        $stream = $response->getBody();
        try {
            $status = $response->getStatusCode();
            if ($status !== 200) {
                throw new \moodle_exception($errorcode, 'local_aiquizgen', '', "HTTP $status, request $requestid");
            }
            return [self::read_provider_response($stream, $deadline, $requestid), $requestid];
        } finally {
            $stream->close();
        }
    }

    /**
     * Reads the response while enforcing the byte limit.
     *
     * @param \Psr\Http\Message\StreamInterface $stream Provider response stream.
     * @param int|float $deadline Monotonic deadline in nanoseconds.
     * @param string $requestid Request identifier.
     * @return array Decoded response.
     */
    private static function read_provider_response(
        \Psr\Http\Message\StreamInterface $stream,
        int|float $deadline,
        string $requestid,
    ): array {
        $contents = '';
        try {
            while (!$stream->eof()) {
                $chunk = $stream->read(min(8192, self::MAX_PROVIDER_BYTES + 1 - strlen($contents)));
                if ($chunk === '') {
                    break;
                }
                $contents .= $chunk;
                if (strlen($contents) > self::MAX_PROVIDER_BYTES || hrtime(true) >= $deadline) {
                    throw new \UnexpectedValueException();
                }
            }
            if (!$stream->eof()) {
                throw new \UnexpectedValueException();
            }
        } catch (\Exception) {
            throw new \moodle_exception('json_parse_error', 'local_aiquizgen', '', $requestid);
        }

        $result = json_decode($contents, true);
        if (!is_array($result)) {
            throw new \moodle_exception('json_parse_error', 'local_aiquizgen', '', $requestid);
        }
        return $result;
    }
}
