import assert from 'node:assert/strict';
import { test } from 'node:test';
import { runAssistant, type AssistantRequest } from '../src/assistant.ts';
import { assistantPilotFromEnv, createAvalaiAssistantProvider, totalAssistantTokens, type AssistantProviderMetric } from '../src/assistant-provider.ts';

const config = { apiKey: 'synthetic-avalai-adapter-test-key', format: 'json_schema' as const };
const origin = 'https://api.avalai.org/v1/chat/completions';
const candidate = {
    schemaVersion: 1, language: 'fa', decision: 'answer',
    directAnswer: { text: 'شتاب صفر است.', evidenceIds: ['E1'] },
    explanation: [{ text: 'بردار سرعت تغییر نمی‌کند.', evidenceIds: ['E1'] }],
    example: null, clarifyingQuestion: null, limitations: [],
};

function request(): AssistantRequest {
    return {
        requestId: 'synthetic-request-1', question: 'شتاب چقدر است؟', language: 'fa', policy: 'explain',
        evidence: [
            { id: 'E1', text: 'اگر بردار سرعت ثابت باشد، شتاب صفر است.' },
            { id: 'E2', text: 'این بخش نامرتبط برای بررسی محدودهٔ پیام است.' },
        ],
        deadlineMs: Date.now() + 5000,
    };
}

function completion(content: unknown, finishReason = 'stop', id = 'avalai-fixture-001'): Response {
    return Response.json({
        choices: [{ finish_reason: finishReason, message: { content: JSON.stringify(content), refusal: null } }],
        usage: { prompt_tokens: 31, completion_tokens: 12, total_tokens: 43 },
    }, { headers: { 'avalai-request-id': id } });
}

test('sends two bounded AvalAI calls, limits verification to cited excerpts, and reports redacted usage', async () => {
    const metrics: AssistantProviderMetric[] = [];
    const submissions: Array<{ url: string; settings: RequestInit | undefined; body: Record<string, unknown> }> = [];
    const provider = createAvalaiAssistantProvider(config, {
        observe: (event) => metrics.push(event),
        fetch: async (url, settings) => {
            const body = JSON.parse(String(settings?.body));
            submissions.push({ url: String(url), settings, body });
            return submissions.length === 1 ? completion(candidate, 'stop', 'avalai-fixture-001') :
                completion({ verdicts: [
                    { blockId: 'directAnswer', verdict: 'supported' }, { blockId: 'explanation:0', verdict: 'supported' },
                ] }, 'stop', 'avalai-fixture-002');
        },
    });
    const input = request();
    assert.deepEqual(await runAssistant(input, provider, new AbortController().signal), { status: 'candidate', candidate });
    assert.equal(submissions.length, 2);
    const headers = submissions.map(({ settings }) => new Headers(settings?.headers));
    assert.deepEqual(submissions.map(({ url, settings }) => [url, settings?.redirect]), [[origin, 'error'], [origin, 'error']]);
    assert.ok(headers.every((value) => value.get('authorization') === 'Bearer ' + config.apiKey));
    assert.notEqual(headers[0].get('x-client-request-id'), headers[1].get('x-client-request-id'));
    assert.equal(submissions[0].settings?.signal, submissions[1].settings?.signal);
    assert.deepEqual(submissions.map(({ body }) => body.stream), [false, false]);
    assert.deepEqual(submissions.map(({ body }) => body.max_completion_tokens), [1400, 800]);
    assert.deepEqual(submissions.map(({ body }) => body.thinking), [undefined, { type: 'disabled' }]);
    assert.deepEqual(submissions.map(({ body }) => (body.response_format as { type: string }).type), ['json_schema', 'json_schema']);
    assert.ok(submissions.every(({ body }) => !Object.hasOwn(body, 'tools')));
    const messages = submissions.map(({ body }) => body.messages as Array<{ role: string; content: string }>);
    assert.deepEqual(messages[0].map(({ role }) => role), ['system', 'user']);
    assert.match(messages[0][0].content, /conflict.*cite both.*abstain/i);
    assert.match(messages[0][1].content, /نامرتبط/);
    assert.doesNotMatch(messages[1][1].content, /نامرتبط/);
    assert.deepEqual(metrics.map(({ elapsedMs, ...event }) => event), [
        {
            requestId: input.requestId, operation: 'generate', outcome: 'ok', httpStatus: 200,
            providerRequestId: 'avalai-fixture-001', usage: { promptTokens: 31, completionTokens: 12, totalTokens: 43 },
        },
        {
            requestId: input.requestId, operation: 'verify', outcome: 'ok', httpStatus: 200,
            providerRequestId: 'avalai-fixture-002', usage: { promptTokens: 31, completionTokens: 12, totalTokens: 43 },
        },
    ]);
    assert.ok(metrics.every(({ elapsedMs }) => elapsedMs >= 0));
});

test('omits DeepSeek-specific controls when using another model', async () => {
    const provider = createAvalaiAssistantProvider({ ...config, model: 'gemini-3.8-flash' }, {
        fetch: async (_url, settings) => {
            const body = JSON.parse(String(settings?.body));
            assert.equal(body.model, 'gemini-3.8-flash');
            assert.ok(!Object.hasOwn(body, 'thinking'));
            return completion({ verdicts: [{ blockId: 'directAnswer', verdict: 'supported' }] });
        },
    });
    const result = await provider.verify([{ blockId: 'directAnswer', text: candidate.directAnswer.text, excerpts: [] }],
        new AbortController().signal, request().requestId);
    assert.deepEqual(result, [{ blockId: 'directAnswer', verdict: 'supported' }]);
});

test('reports combined usage only after both operations have reported their tokens', () => {
    const generation: AssistantProviderMetric = {
        requestId: 'fixture-usage', operation: 'generate', outcome: 'ok', elapsedMs: 180,
        usage: { promptTokens: 10, completionTokens: 4, totalTokens: 14 },
    };
    const verification: AssistantProviderMetric = {
        requestId: 'fixture-usage', operation: 'verify', outcome: 'cancelled', elapsedMs: 200,
    };
    assert.equal(totalAssistantTokens([generation]), null);
    assert.equal(totalAssistantTokens([generation, verification]), null);
    assert.equal(totalAssistantTokens([generation, {
        ...verification, outcome: 'ok', usage: { promptTokens: 6, completionTokens: 3, totalTokens: 9 },
    }]), 23);
});

test('sends each cited excerpt once when several blocks cite an in-budget transcript', async () => {
    const evidence = Array.from({ length: 9 }, (_, i) => ({ id: 'E' + (i + 1), text: 'آ'.repeat(1800) }));
    const block = { text: 'توضیح درس', evidenceIds: evidence.map(({ id }) => id) };
    const expanded = { ...candidate, directAnswer: block, explanation: Array.from({ length: 8 }, () => block) };
    let calls = 0;
    const provider = createAvalaiAssistantProvider(config, {
        fetch: async (_url, settings) => {
            if (++calls === 1) {
                return completion(expanded);
            }
            const body = JSON.parse(String(settings?.body));
            const payload = JSON.parse(body.messages[1].content);
            assert.deepEqual(payload.evidence, evidence);
            assert.equal(payload.blocks.length, 9);
            assert.ok(payload.blocks.every((item: { evidenceIds: string[]; excerpts?: unknown }) =>
                item.evidenceIds.length === 9 && item.excerpts === undefined));
            return completion({ verdicts: [
                { blockId: 'directAnswer', verdict: 'supported' },
                ...Array.from({ length: 8 }, (_, i) => ({ blockId: 'explanation:' + i, verdict: 'supported' })),
            ] });
        },
    });
    assert.deepEqual(await runAssistant({ ...request(), evidence }, provider, new AbortController().signal),
        { status: 'candidate', candidate: expanded });
    assert.equal(calls, 2);
});

test('uses JSON-object mode only when explicitly selected', async () => {
    let calls = 0;
    const provider = createAvalaiAssistantProvider({ ...config, format: 'json_object' }, {
        fetch: async (_url, settings) => {
            calls++;
            assert.deepEqual(JSON.parse(String(settings?.body)).response_format, { type: 'json_object' });
            return completion(candidate);
        },
    });
    assert.deepEqual(await provider.generate(request(), new AbortController().signal), candidate);
    assert.equal(calls, 1);
});

for (const [label, make, expected] of [
    ['throttled', () => new Response('private prompt and credential contents', { status: 429 }), 'throttled'],
    ['non-JSON', () => new Response('private prompt and credential contents'), 'invalid_response'],
    ['malformed content', () => Response.json({
        choices: [{ finish_reason: 'stop', message: { content: 'private prompt and credential contents' } }],
    }), 'invalid_response'],
    ['truncated', () => completion(candidate, 'length'), 'incomplete'],
    ['oversized body', () => new Response('s'.repeat(270_000)), 'invalid_response'],
] as const) {
    test(`fails closed for the ${label} provider response without exposing private error content`, async () => {
        let calls = 0;
        const metrics: AssistantProviderMetric[] = [];
        const provider = createAvalaiAssistantProvider(config, {
            fetch: async () => { calls++; return make(); },
            observe: (event) => metrics.push(event),
        });
        await assert.rejects(provider.generate(request(), new AbortController().signal),
            { message: 'Assistant provider request failed: ' + expected });
        assert.equal(calls, 1);
        assert.equal(metrics[0]?.outcome, expected);
        assert.doesNotMatch(JSON.stringify(metrics), /private prompt|credential contents|synthetic-avalai-adapter-test-key/);
    });
}

test('the remaining assistant deadline cancels the real adapter verification request', async () => {
    let cancellation: Promise<void> | undefined;
    let calls = 0;
    const metrics: AssistantProviderMetric[] = [];
    const provider = createAvalaiAssistantProvider(config, {
        observe: (event) => metrics.push(event),
        fetch: async (_url, settings) => {
            calls++;
            if (calls === 1) {
                return completion(candidate);
            }
            return await new Promise<Response>((_, reject) => {
                cancellation = new Promise((resolve) => {
                    settings?.signal?.addEventListener('abort', () => {
                        reject(new Error('private provider error payload'));
                        resolve();
                    }, { once: true });
                });
            });
        },
    });
    const keepAlive = setInterval(() => {}, 250);
    try {
        const input = { ...request(), deadlineMs: Date.now() + 250 };
        assert.deepEqual(await runAssistant(input, provider, new AbortController().signal), { status: 'unavailable' });
        assert.ok(cancellation);
        await cancellation;
        assert.equal(calls, 2);
        assert.equal(metrics.at(-1)?.outcome, 'cancelled');
    } finally {
        clearInterval(keepAlive);
    }
});

test('requires a separate opt-in, dedicated credential, and one named synthetic installation', () => {
    assert.equal(assistantPilotFromEnv({ RAYESH_ASSISTANT_AVALAI_API_KEY: config.apiKey }), undefined);
    const enabled = { RAYESH_ENABLE_SYNTHETIC_GENERATED_EXPLAIN: '1' };
    assert.throws(() => assistantPilotFromEnv(enabled), /pilot installation/);
    assert.throws(() => assistantPilotFromEnv({ ...enabled, RAYESH_ASSISTANT_PILOT_INSTALLATION: 'approved-synthetic' }), /configuration/);
    assert.throws(() => createAvalaiAssistantProvider({ ...config, baseUrl: 'https://unapproved.example/v1' }), /configuration/);
    const selected = assistantPilotFromEnv({
        ...enabled, RAYESH_ASSISTANT_PILOT_INSTALLATION: 'approved-synthetic', RAYESH_ASSISTANT_AVALAI_API_KEY: config.apiKey,
    });
    assert.equal(selected?.installation, 'approved-synthetic');
});
