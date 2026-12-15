import assert from 'node:assert/strict';
import { test } from 'node:test';
import { setImmediate } from 'node:timers/promises';
import { AssistantRequests } from '../src/assistant-requests.ts';
import type { AssistantProvider, AssistantRequest } from '../src/assistant.ts';

function request(): AssistantRequest {
    return {
        requestId: 'queue-fixture', question: 'شتاب چقدر است؟', language: 'fa', policy: 'explain',
        evidence: [{ id: 'E1', text: 'شتاب صفر است.' }], deadlineMs: Date.now() + 5000,
    };
}
const candidate = {
    schemaVersion: 1, language: 'fa', decision: 'answer',
    directAnswer: { text: 'شتاب صفر است.', evidenceIds: ['E1'] },
    explanation: [{ text: 'طبق متن شتاب صفر است.', evidenceIds: ['E1'] }],
    example: null, clarifyingQuestion: null, limitations: [],
};
const unavailable = { status: 'unavailable' };

test('only the submitting installation and owner can collect the buffered candidate once', async () => {
    const queue = new AssistantRequests();
    let complete!: (candidate: unknown) => void;
    const completion = new Promise((resolve) => { complete = resolve; });
    const provider: AssistantProvider = {
        generate: async () => completion,
        verify: async (blocks) => blocks.map(({ blockId }) => ({ blockId, verdict: 'supported' })),
    };
    const accepted = queue.submit('origin', 'owner', request(), provider);
    assert.equal(accepted.status, 'pending');
    if (accepted.status !== 'pending') {
        return;
    }
    const { id } = accepted;
    assert.deepEqual(queue.poll('origin', 'owner', id), { status: 'pending', id });
    assert.deepEqual(queue.poll('other-origin', 'owner', id), unavailable);
    assert.deepEqual(queue.poll('origin', 'other-owner', id), unavailable);
    assert.deepEqual(queue.submit('origin', 'owner', { ...request(), requestId: 'another-question' }, provider), unavailable);

    complete(candidate);
    await setImmediate();
    assert.deepEqual(queue.poll('origin', 'owner', id), { status: 'candidate', candidate });
    assert.deepEqual(queue.poll('origin', 'owner', id), unavailable);
});

test('refuses elapsed deadlines and drops results past the collection window', async () => {
    let now = Date.now();
    const queue = new AssistantRequests(() => now);
    let calls = 0;
    const provider: AssistantProvider = {
        generate: async () => { calls++; return candidate; },
        verify: async (blocks) => blocks.map(({ blockId }) => ({ blockId, verdict: 'supported' })),
    };
    assert.deepEqual(queue.submit('origin', 'owner', { ...request(), deadlineMs: now - 1 }, provider), unavailable);
    assert.equal(calls, 0);
    const accepted = queue.submit('origin', 'owner', request(), provider);
    assert.equal(accepted.status, 'pending');
    if (accepted.status !== 'pending') {
        return;
    }
    await setImmediate();
    now += 60_000;
    assert.deepEqual(queue.poll('origin', 'owner', accepted.id), unavailable);
    assert.equal(calls, 1);
});
