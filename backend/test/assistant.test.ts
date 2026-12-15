import assert from 'node:assert/strict';
import { test } from 'node:test';
import { runAssistant, type AssistantProvider, type AssistantRequest } from '../src/assistant.ts';

function request(): AssistantRequest {
    return {
        requestId: 'demo-request',
        question: 'آیا خودرو در پیچ شتاب دارد؟',
        language: 'fa',
        policy: 'explain',
        evidence: [
            { id: 'E1', text: 'تغییر جهت حرکت به معنی تغییر بردار سرعت است.' },
            { id: 'E2', text: 'شتاب برابر نرخ تغییر بردار سرعت است.' },
        ],
        deadlineMs: Date.now() + 5000,
    };
}

const candidate = {
    schemaVersion: 1,
    language: 'fa',
    decision: 'answer',
    directAnswer: { text: 'بله، خودرو در پیچ شتاب دارد.', evidenceIds: ['E1', 'E2'] },
    explanation: [{ text: 'تغییر جهت باعث تغییر بردار سرعت می‌شود.', evidenceIds: ['E1'] }],
    example: null,
    clarifyingQuestion: null,
    limitations: [],
};

const unavailable = { status: 'unavailable' };

test('returns a Persian candidate only after every block receives a supported verdict', async () => {
    let verifications = 0;
    const provider: AssistantProvider = {
        generate: async () => candidate,
        verify: async (blocks) => {
            verifications++;
            assert.deepEqual(blocks.map(({ blockId, excerpts }) => [blockId, excerpts.map(({ id }) => id)]),
                [['directAnswer', ['E1', 'E2']], ['explanation:0', ['E1']]]);
            return blocks.map(({ blockId }) => ({ blockId, verdict: 'supported' }));
        },
    };
    assert.deepEqual(await runAssistant(request(), provider, new AbortController().signal), { status: 'candidate', candidate });
    assert.equal(verifications, 1);
});

for (const [label, invalid] of [
    ['malformed candidate', { ...candidate, explanation: [] }],
    ['unknown evidence ID', { ...candidate, directAnswer: { ...candidate.directAnswer, evidenceIds: ['E5'] } }],
    ['duplicate evidence IDs in a block', { ...candidate, directAnswer: { ...candidate.directAnswer, evidenceIds: ['E1', 'E1'] } }],
    ['model-provided citation metadata', { ...candidate, directAnswer: { ...candidate.directAnswer, url: 'https://example.invalid' } }],
] as const) {
    test(`rejects ${label} before verification`, async () => {
        let verifications = 0;
        const provider: AssistantProvider = {
            generate: async () => invalid,
            verify: async () => { verifications++; return []; },
        };
        assert.deepEqual(await runAssistant(request(), provider, new AbortController().signal), unavailable);
        assert.equal(verifications, 0);
    });
}

for (const [label, change] of [
    ['duplicate evidence IDs in the request', (input: AssistantRequest) => ({ ...input, evidence: [input.evidence[0], input.evidence[0]] })],
    ['oversized evidence', (input: AssistantRequest) => ({ ...input, evidence: [{ id: 'E1', text: 'ش'.repeat(20_000) }] })],
    ['an expired deadline', (input: AssistantRequest) => ({ ...input, deadlineMs: Date.now() - 1 })],
] as const) {
    test(`does not dispatch ${label}`, async () => {
        let generations = 0;
        const provider: AssistantProvider = {
            generate: async () => { generations++; return candidate; },
            verify: async () => [],
        };
        assert.deepEqual(await runAssistant(change(request()), provider, new AbortController().signal), unavailable);
        assert.equal(generations, 0);
    });
}

test('withholds a precise acceleration value that real cited passages do not support', async () => {
    const unsupported = {
        ...candidate, directAnswer: { text: 'شتاب خودرو ۵ متر بر مجذور ثانیه است.', evidenceIds: ['E1'] },
    };
    const provider: AssistantProvider = {
        generate: async () => unsupported,
        verify: async (blocks) => blocks.map(({ blockId }) =>
            ({ blockId, verdict: blockId === 'directAnswer' ? 'unsupported' : 'supported' })),
    };
    assert.deepEqual(await runAssistant(request(), provider, new AbortController().signal), unavailable);
});

for (const [label, verification] of [
    ['an uncertain verdict', [{ blockId: 'directAnswer', verdict: 'uncertain' }, { blockId: 'explanation:0', verdict: 'supported' }]],
    ['a missing verdict', [{ blockId: 'directAnswer', verdict: 'supported' }]],
    ['a duplicate verdict', [{ blockId: 'directAnswer', verdict: 'supported' }, { blockId: 'directAnswer', verdict: 'supported' }]],
] as const) {
    test(`withholds the candidate after ${label}`, async () => {
        const provider: AssistantProvider = { generate: async () => candidate, verify: async () => verification };
        assert.deepEqual(await runAssistant(request(), provider, new AbortController().signal), unavailable);
    });
}

test('shares the deadline with verification and returns no prose when the verifier stalls', async () => {
    let generationSignal: AbortSignal | undefined;
    let verificationSignal: AbortSignal | undefined;
    const provider: AssistantProvider = {
        generate: async (_input, signal) => { generationSignal = signal; return candidate; },
        verify: (_blocks, signal) => {
            verificationSignal = signal;
            return new Promise(() => {});
        },
    };
    // Keep the process alive even if the only pending timer is the service's unref'ed deadline.
    const keepAlive = setInterval(() => {}, 250);
    try {
        assert.deepEqual(await runAssistant({ ...request(), deadlineMs: Date.now() + 200 }, provider,
            new AbortController().signal), unavailable);
        assert.ok(verificationSignal?.aborted);
        assert.equal(verificationSignal, generationSignal);
    } finally {
        clearInterval(keepAlive);
    }
});

for (const decision of ['clarify', 'abstain'] as const) {
    test(`validates a non-answer candidate that can ${decision}`, async () => {
        const fallback = {
            ...candidate, decision, directAnswer: null, explanation: [],
            clarifyingQuestion: decision === 'clarify' ? { text: 'مسیر مستقیم است یا منحنی؟', evidenceIds: [] } : null,
            limitations: decision === 'abstain' ? [{ text: 'شواهد کافی برای پاسخ در دسترس نیست.', evidenceIds: [] }] : [],
        };
        const provider: AssistantProvider = {
            generate: async () => fallback,
            verify: async (blocks) => blocks.map(({ blockId }) => ({ blockId, verdict: 'supported' })),
        };
        assert.deepEqual(await runAssistant(request(), provider, new AbortController().signal), { status: 'candidate', candidate: fallback });
    });
}
