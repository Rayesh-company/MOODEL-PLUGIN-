import { spawn } from 'node:child_process';
import { createHash, randomUUID } from 'node:crypto';
import { once } from 'node:events';
import { mkdtemp, rm, writeFile } from 'node:fs/promises';
import type { AddressInfo } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';
import { test } from 'node:test';
import type { TestContext } from 'node:test';
import assert from 'node:assert/strict';
import pg from 'pg';
import { createProcessingServer } from '../src/api.ts';
import { initialize, ProcessingJobs } from '../src/jobs.ts';
import { runQuizJob } from '../src/quiz-worker.ts';
import { loadMediaFixture, runMediaJob } from '../src/media-worker.ts';
import type { ProcessingServerOptions } from '../src/api.ts';

const database = process.env.RAYESH_TEST_DATABASE_URL;
if (!database || new URL(database).pathname !== '/rayesh_processing_fixture') {
    throw new Error('Tests require a disposable rayesh_processing_fixture PostgreSQL database.');
}

const tokenA = 'synthetic-installation-a-credential';
const tokenB = 'synthetic-installation-b-credential';
const installations = { alpha: tokenA, beta: tokenB };
const sample = { workload: 'quiz', courseId: '23', intent: { sourceRevision: 'example-1' } };

async function fixture(t: TestContext, policy?: unknown) {
    const schema = 'fixture_' + randomUUID().replaceAll('-', '');
    const admin = new pg.Pool({ connectionString: database });
    await admin.query(`CREATE SCHEMA ${schema}`);
    const pool = new pg.Pool({ connectionString: database, options: `-c search_path=${schema}` });
    t.after(async () => {
        await pool.end();
        await admin.query(`DROP SCHEMA ${schema} CASCADE`);
        await admin.end();
    });
    await initialize(pool);
    const jobs = new ProcessingJobs(pool, policy);
    const start = async (options?: ProcessingServerOptions, credentials = installations) => {
        const server = createProcessingServer(jobs, credentials, options);
        server.listen(0, '127.0.0.1');
        await once(server, 'listening');
        return {
            url: `http://127.0.0.1:${(server.address() as AddressInfo).port}/v1/jobs`,
            stop: () => new Promise<void>((resolve) => server.close(() => resolve())),
        };
    };
    const storedIntent = async (id: string) => (await pool.query(
        'SELECT intent FROM processing_jobs WHERE id = $1', [id],
    )).rows[0]?.intent;
    const expireCancellation = async (installation: string, key: string) => pool.query(
        'UPDATE processing_cancellations SET expires_at = clock_timestamp() - interval \'1 second\' WHERE installation = $1 AND idempotency_key = $2',
        [installation, key],
    );
    return { jobs, start, storedIntent, expireCancellation, pool, schema };
}

async function installationIdentity(url: string, token: string): Promise<string> {
    const response = await fetch(url.replace('/jobs', '/identity'), { headers: { Authorization: `Bearer ${token}` } });
    assert.equal(response.status, 200);
    const identity = await response.json();
    assert.deepEqual(Object.keys(identity), ['installationId']);
    assert.match(identity.installationId, /^[\da-f-]{36}$/);
    return identity.installationId;
}

test('requires a bound installation identity before dispatching an assistant request', async (t) => {
    const { start } = await fixture(t);
    let generations = 0;
    const candidate = {
        schemaVersion: 1, language: 'fa', decision: 'answer',
        directAnswer: { text: 'شتاب صفر است.', evidenceIds: ['E1'] },
        explanation: [{ text: 'بردار سرعت ثابت است.', evidenceIds: ['E1'] }],
        example: null, clarifyingQuestion: null, limitations: [],
    };
    const api = await start({
        assistantInstallation: 'alpha',
        assistantProvider: {
            generate: async () => { generations++; return candidate; },
            verify: async (blocks) => blocks.map(({ blockId }) => ({ blockId, verdict: 'supported' })),
        },
    });
    t.after(api.stop);
    const disabled = await start();
    t.after(disabled.stop);
    const origin = await installationIdentity(api.url, tokenA);
    const otherOrigin = await installationIdentity(api.url, tokenB);
    const submit = (url: string, headers: Record<string, string>) => fetch(url.replace('/jobs', '/assistant/answer'), {
        method: 'POST', headers: { 'Content-Type': 'application/json', ...headers },
        body: JSON.stringify({
            requestId: 'demo-request', question: 'شتاب چقدر است؟', language: 'fa', policy: 'explain',
            evidence: [{ id: 'E1', text: 'وقتی بردار سرعت ثابت باشد شتاب صفر است.' }], deadlineMs: Date.now() + 5000,
        }),
    });
    const originHeader = { 'X-Rayesh-Installation-Id': origin };
    assert.equal((await submit(api.url, originHeader)).status, 401);
    assert.equal((await submit(api.url, { Authorization: `Bearer ${tokenA}` })).status, 400);
    assert.equal((await submit(api.url, { Authorization: `Bearer ${tokenB}`, ...originHeader })).status, 409);
    const other = await submit(api.url, { Authorization: `Bearer ${tokenB}`, 'X-Rayesh-Installation-Id': otherOrigin });
    assert.deepEqual(await other.json(), { status: 'unavailable' });
    assert.equal(generations, 0);

    const headers = { Authorization: `Bearer ${tokenA}`, ...originHeader };
    const unavailable = await submit(disabled.url, headers);
    assert.equal(unavailable.status, 200);
    assert.deepEqual(await unavailable.json(), { status: 'unavailable' });
    const response = await submit(api.url, headers);
    assert.equal(response.status, 200);
    assert.equal(response.headers.get('cache-control'), 'no-store');
    assert.deepEqual(await response.json(), { status: 'candidate', candidate });
    assert.equal(generations, 1);
});

test('submits asynchronous assistance and scopes each poll to the submitting owner', async (t) => {
    const { start } = await fixture(t);
    let finish!: (candidate: unknown) => void;
    const completion = new Promise((resolve) => { finish = resolve; });
    const candidate = {
        schemaVersion: 1, language: 'fa', decision: 'answer',
        directAnswer: { text: 'شتاب صفر است.', evidenceIds: ['E1'] },
        explanation: [{ text: 'طبق متن شتاب صفر است.', evidenceIds: ['E1'] }],
        example: null, clarifyingQuestion: null, limitations: [],
    };
    const api = await start({
        assistantInstallation: 'alpha',
        assistantProvider: {
            generate: async () => completion,
            verify: async (blocks) => blocks.map(({ blockId }) => ({ blockId, verdict: 'supported' })),
        },
    });
    t.after(api.stop);
    const origin = await installationIdentity(api.url, tokenA);
    const endpoint = api.url.replace('/jobs', '/assistant/answer-requests');
    const owner = '1'.repeat(32);
    const headers = { Authorization: `Bearer ${tokenA}`, 'Content-Type': 'application/json',
        'X-Rayesh-Installation-Id': origin, 'X-Rayesh-Assistant-Owner': owner };
    const submitted = await fetch(endpoint, { method: 'POST', headers, body: JSON.stringify({
        requestId: 'queue-fixture', question: 'شتاب چقدر است؟', language: 'fa', policy: 'explain',
        evidence: [{ id: 'E1', text: 'شتاب صفر است.' }], deadlineMs: Date.now() + 5000,
    }) });
    assert.equal(submitted.status, 202);
    const receipt = await submitted.json();
    assert.equal(receipt.status, 'pending');
    assert.match(receipt.id, /^[a-f0-9-]{36}$/);
    assert.deepEqual(Object.keys(receipt).sort(), ['id', 'status']);
    const poll = (pollOwner: string) => fetch(endpoint + '/' + receipt.id + '/poll', {
        method: 'POST', headers: { ...headers, 'X-Rayesh-Assistant-Owner': pollOwner },
    });
    assert.deepEqual(await (await poll('2'.repeat(32))).json(), { status: 'unavailable' });
    assert.deepEqual(await (await poll(owner)).json(), receipt);
    finish(candidate);
    assert.deepEqual(await (await poll(owner)).json(), { status: 'candidate', candidate });
    assert.deepEqual(await (await poll(owner)).json(), { status: 'unavailable' });
});

/** Makes one valid local mono PCM test recording without an encoder dependency. */
function fixtureWav(seconds: number): Buffer {
    const body = Buffer.alloc(44 + 32_000 * seconds);
    body.write('RIFF', 0);
    body.writeUInt32LE(body.length - 8, 4);
    body.write('WAVEfmt ', 8);
    body.writeUInt32LE(16, 16);
    body.writeUInt16LE(1, 20);
    body.writeUInt16LE(1, 22);
    body.writeUInt32LE(16_000, 24);
    body.writeUInt32LE(32_000, 28);
    body.writeUInt16LE(2, 32);
    body.writeUInt16LE(16, 34);
    body.write('data', 36);
    body.writeUInt32LE(body.length - 44, 40);
    return body;
}

test('only scoped binary admission accepts the exact bounded WAV', async (t) => {
    const { jobs, start, pool } = await fixture(t);
    const body = fixtureWav(3);
    const fingerprint = createHash('sha256').update(body).digest('hex');
    const api = await start({ workloads: new Set(['media', 'quiz']),
        mediaRecordings: new Map([[fingerprint, { bytes: body.length, durationMs: 3000 }]]) });
    t.after(api.stop);
    const origin = await installationIdentity(api.url, tokenA);
    const headers = { Authorization: `Bearer ${tokenA}`, 'Content-Type': 'audio/wav', 'Idempotency-Key': 'first-audio',
        'X-Rayesh-Installation-Id': origin, 'X-Rayesh-Course-Id': '32', 'X-Rayesh-Source-Revision': '61',
        'X-Rayesh-Source-Sha256': fingerprint, 'X-Rayesh-Range-Start-Ms': '0', 'X-Rayesh-Range-End-Ms': '3000',
        'X-Rayesh-Language': 'fa' };
    const submit = (updates: Record<string, string> = {}, audio: Buffer = body) => fetch(api.url + '/media', {
        method: 'POST', headers: { ...headers, ...updates }, body: new Uint8Array(audio),
    });
    assert.equal((await submit({ Authorization: `Bearer ${tokenB}` })).status, 409);
    assert.equal((await submit({ 'X-Rayesh-Installation-Id': '' })).status, 400);
    assert.equal((await submit({ 'Content-Type': 'application/json' })).status, 415);
    assert.equal((await submit({ 'Content-Encoding': 'gzip' })).status, 415);
    assert.equal((await submit({ 'X-Rayesh-Language': 'unknown' })).status, 400);
    assert.equal((await submit({ 'X-Rayesh-Range-End-Ms': '3001' })).status, 422);
    assert.equal((await submit({ 'X-Rayesh-Source-Sha256': 'a'.repeat(64) })).status, 422);
    const unreviewed = Buffer.from(body);
    unreviewed[44] = 1;
    const rejected = await submit({ 'X-Rayesh-Source-Sha256': createHash('sha256').update(unreviewed).digest('hex') }, unreviewed);
    assert.equal(rejected.status, 422);
    assert.deepEqual(await rejected.json(), { error: 'media_not_in_fixture' });
    assert.equal((await pool.query('SELECT 1 FROM processing_job_media')).rowCount, 0);
    assert.equal((await submit({}, Buffer.alloc(2 * 1024 * 1024 + 1))).status, 413);
    const malformed = Buffer.from(body);
    malformed.writeUInt32LE(0xFFFFFFFE, 40);
    assert.equal((await submit({ 'X-Rayesh-Source-Sha256': createHash('sha256').update(malformed).digest('hex') }, malformed)).status,
        422);
    const withMetadata = Buffer.concat([body, Buffer.from('LIST\u0004\u0000\u0000\u0000tag!')]);
    withMetadata.writeUInt32LE(withMetadata.length - 8, 4);
    assert.equal((await submit({ 'X-Rayesh-Source-Sha256': createHash('sha256').update(withMetadata).digest('hex') }, withMetadata))
        .status, 422);

    const accepted = await submit();
    assert.equal(accepted.status, 201);
    const receipt = await accepted.json();
    assert.equal(receipt.workload, 'media');
    const retry = await submit();
    assert.equal(retry.status, 200);
    assert.deepEqual(await retry.json(), receipt);
    assert.equal((await submit({ 'X-Rayesh-Range-End-Ms': '2500' })).status, 409);
    assert.equal((await submit({ 'Idempotency-Key': 'second-audio', 'X-Rayesh-Source-Revision': '0' })).status, 400);
    const binary = await pool.query('SELECT wav FROM processing_job_media WHERE id = $1', [receipt.id]);
    assert.deepEqual(binary.rows[0].wav, body);
    const attempt = await jobs.claim('media', 5000);
    assert.ok(attempt);
    assert.equal(attempt.id, receipt.id);
    assert.deepEqual(await jobs.loadMedia(receipt.id, attempt.token), body);
    assert.equal((await jobs.cancel('alpha', receipt.id)).status, 'cancelled');
    assert.equal(await jobs.complete(receipt.id, attempt.token, { stale: 'fixture' }), false);
    assert.equal(await jobs.loadMedia(receipt.id, attempt.token), undefined);
    assert.equal((await pool.query('SELECT 1 FROM processing_job_media WHERE id = $1', [receipt.id])).rowCount, 0);

    const erasing = await submit({ 'Idempotency-Key': 'erased-audio' });
    assert.equal(erasing.status, 201);
    const erasureReceipt = await erasing.json();
    assert.deepEqual(await jobs.eraseByKey('alpha', 'erased-audio'), { status: 'erased' });
    assert.equal((await pool.query('SELECT 1 FROM processing_job_media WHERE id = $1', [erasureReceipt.id])).rowCount, 0);
});

test('the media worker binds mixed-language transcript windows and releases the private WAV', async (t) => {
    const { jobs, pool } = await fixture(t);
    const directory = await mkdtemp(join(tmpdir(), 'rayesh-media-test-'));
    t.after(() => rm(directory, { recursive: true, force: true }));
    const body = fixtureWav(3);
    const fingerprint = createHash('sha256').update(body).digest('hex');
    const manifestPath = join(directory, 'manifest.json');
    const reference = [
        { startMs: 0, endMs: 500, language: 'fa', text: 'مشتق تابع' },
        { startMs: 1000, endMs: 2000, language: 'en', text: 'Gradient descent' },
        { startMs: 2000, endMs: 3000, language: 'fa', text: 'نرخ یادگیری' },
    ];
    await writeFile(manifestPath, JSON.stringify({ schemaVersion: 1,
        recordings: [{ sha256: fingerprint, bytes: body.length, durationMs: 3000, segments: reference }] }));
    const recordings = await loadMediaFixture(manifestPath);
    const submit = (key: string, startMs: number, endMs: number, audio: Buffer = body) => jobs.submitMedia('alpha', key, '32', {
        kind: 'transcript_request', sourceRevisionId: 61, fingerprint: createHash('sha256').update(audio).digest('hex'),
        language: 'fa', requestedRange: { startMs, endMs },
    }, audio);

    const whole = (await submit('whole', 0, 3000)).job;
    assert.equal(await runMediaJob(jobs, recordings), true);
    assert.deepEqual((await jobs.status('alpha', whole.id)).result, {
        kind: 'transcript_candidate', sourceRevisionId: 61, fingerprint, durationMs: 3000,
        requestedRange: { startMs: 0, endMs: 3000 }, segments: reference,
        coverage: { coveredRanges: [{ startMs: 0, endMs: 500 }, { startMs: 1000, endMs: 3000 }],
            missingRanges: [{ startMs: 500, endMs: 1000 }] },
    });

    const partial = (await submit('partial', 250, 2500)).job;
    assert.equal(await runMediaJob(jobs, recordings), true);
    assert.deepEqual((await jobs.status('alpha', partial.id)).result, {
        kind: 'transcript_candidate', sourceRevisionId: 61, fingerprint, durationMs: 3000,
        requestedRange: { startMs: 250, endMs: 2500 }, segments: [reference[1]],
        coverage: { coveredRanges: [{ startMs: 1000, endMs: 2000 }],
            missingRanges: [{ startMs: 250, endMs: 1000 }, { startMs: 2000, endMs: 2500 }] },
    });

    const unrecognized = Buffer.from(body);
    unrecognized[44] = 1;
    const rejected = (await submit('unknown', 0, 3000, unrecognized)).job;
    assert.equal(await runMediaJob(jobs, recordings), true);
    assert.deepEqual((await jobs.status('alpha', rejected.id)).result,
        { kind: 'transcript_candidate_error', code: 'media_not_in_fixture' });
    assert.equal((await pool.query('SELECT 1 FROM processing_job_media')).rowCount, 0);
    assert.equal(await runMediaJob(jobs, recordings), false);
});

test('knowledge search scopes exact authorized revisions before Persian or mixed-script ranking', async (t) => {
    const { start, pool } = await fixture(t);
    const api = await start();
    t.after(api.stop);
    const originA = await installationIdentity(api.url, tokenA);
    const originB = await installationIdentity(api.url, tokenB);
    const request = (action: 'index' | 'search', body: unknown, token = tokenA, origin = originA) =>
        fetch(api.url.replace('/jobs', `/knowledge/${action}`), {
            method: 'POST', headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json',
                'X-Rayesh-Installation-Id': origin }, body: JSON.stringify(body),
        });
    const one = { publicationId: 31, artifactRevisionId: 51, sourceRevisionId: 71, fingerprint: 'a'.repeat(64) };
    const two = { publicationId: 32, artifactRevisionId: 52, sourceRevisionId: 72, fingerprint: 'b'.repeat(64) };
    const record = { courseId: '23', ...one, segments: [
        { startMs: 0, endMs: 3938, language: 'fa', text: 'مشتق آهنگ تغيير تابع را نشان می‌دهد.' },
        { startMs: 5138, endMs: 8027, language: 'en', text: 'Gradient descent uses a learning rate.' },
        { startMs: 8027, endMs: 12204, language: 'fa', text: 'نرخ يادگيری اندازهٔ گام را تعیین می‌کند.' },
    ] };
    const denied = [{ startMs: 0, endMs: 1000, language: 'fa', text: 'مشتق تابع مشتق تابع private-citation' }];
    assert.equal((await request('index', record, tokenA, '')).status, 400);
    assert.equal((await request('index', record, tokenB, originA)).status, 409);
    assert.deepEqual(await (await request('index', record)).json(), { courseId: '23', ...one, status: 'ready' });
    assert.equal((await request('index', record)).status, 200);
    assert.equal((await request('index', { ...record, segments: denied })).status, 409);
    assert.equal((await request('index', { ...record, ...two, segments: denied })).status, 200);
    assert.equal((await request('index', { ...record, courseId: '24', segments: denied })).status, 200);
    assert.equal((await request('index', { ...record, segments: denied }, tokenB, originB)).status, 200);
    assert.equal((await request('index', { ...record, publicationId: 33,
        segments: [{ ...record.segments[0] }, { ...record.segments[1], startMs: 3937 }] })).status, 400);

    const base = { courseId: '23', allowed: [one], query: 'مُشتـق تغيير تابع', limit: 1 };
    assert.deepEqual(await (await request('search', base)).json(), { status: 'ready', hits: [{ ...one, ...record.segments[0] }] });
    assert.deepEqual(await (await request('search', { ...base, query: 'GRADIENT Learning rate' })).json(),
        { status: 'ready', hits: [{ ...one, ...record.segments[1] }] });
    assert.deepEqual(await (await request('search', { ...base, query: 'نرخ یادگیری' })).json(),
        { status: 'ready', hits: [{ ...one, ...record.segments[2] }] });
    assert.deepEqual(await (await request('search', { ...base, query: 'private-citation' })).json(), { status: 'ready', hits: [] });
    assert.deepEqual(await (await request('search', { ...base, query: 'secret', allowed: [] })).json(), { status: 'ready', hits: [] });
    assert.deepEqual(await (await request('search', { ...base, query: '∑' })).json(), { status: 'ready', hits: [] });
    assert.deepEqual(await (await request('search', { ...base, allowed: [one, { ...two, fingerprint: 'f'.repeat(64) }] })).json(),
        { status: 'index_unavailable', hits: [] });
    assert.deepEqual(await (await request('search', { ...base, allowed: [two] }, tokenB, originB)).json(),
        { status: 'index_unavailable', hits: [] });
    assert.deepEqual(await (await request('search', { ...base, courseId: '24', allowed: [two] })).json(),
        { status: 'index_unavailable', hits: [] });
    assert.equal((await request('search', base, tokenB, originA)).status, 409);
    assert.equal((await request('search', { ...base, allowed: [one, one] })).status, 400);
    await pool.query(`DELETE FROM knowledge_segments WHERE installation = 'alpha' AND course_id = '23'
      AND publication_id = $1 AND start_ms = 5138`, [one.publicationId]);
    assert.deepEqual(await (await request('search', base)).json(), { status: 'index_unavailable', hits: [] });
    assert.equal((await request('index', record)).status, 200);
    assert.deepEqual(await (await request('search', { ...base, query: 'gradient learning rate' })).json(),
        { status: 'ready', hits: [{ ...one, ...record.segments[1] }] });
});

test('revoked knowledge stays tombstoned against delayed rebuild and API restart', async (t) => {
    const { start, pool } = await fixture(t);
    let api = await start();
    t.after(() => api.stop());
    const originA = await installationIdentity(api.url, tokenA);
    const originB = await installationIdentity(api.url, tokenB);
    const request = (action: 'index' | 'search' | 'revoke', body: unknown, token = tokenA, origin = originA) =>
        fetch(api.url.replace('/jobs', `/knowledge/${action}`), {
            method: 'POST', headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json',
                'X-Rayesh-Installation-Id': origin }, body: JSON.stringify(body),
        });
    const one = { publicationId: 31, artifactRevisionId: 51, sourceRevisionId: 71, fingerprint: 'a'.repeat(64) };
    const missing = { ...one, publicationId: 32 };
    const segments = [{ startMs: 5138, endMs: 8027, language: 'en', text: 'Gradient descent uses a learning rate.' }];
    const course = { courseId: '23', ...one };
    const record = { ...course, segments };
    const search = { courseId: '23', allowed: [one], query: 'gradient descent', limit: 1 };

    assert.equal((await request('index', record)).status, 200);
    assert.equal((await request('index', { ...record, courseId: '24' })).status, 200);
    assert.equal((await request('index', record, tokenB, originB)).status, 200);
    assert.equal((await request('revoke', course, tokenB, originA)).status, 409);
    assert.equal((await request('revoke', { ...course, fingerprint: 'e'.repeat(64) })).status, 409);
    assert.deepEqual(await (await request('search', search)).json(), { status: 'ready', hits: [{ ...one, ...segments[0] }] });
    for (let retry = 0; retry < 2; retry++) {
        assert.deepEqual(await (await request('revoke', course)).json(), { ...course, status: 'revoked' });
    }
    assert.equal((await pool.query(`SELECT 1 FROM knowledge_segments WHERE installation = 'alpha' AND course_id = '23'`)).rowCount, 0);
    assert.equal((await pool.query(`SELECT 1 FROM knowledge_publications WHERE installation = 'alpha' AND course_id = '23'`)).rowCount, 0);
    assert.deepEqual(await (await request('search', search)).json(), { status: 'index_unavailable', hits: [] });
    assert.equal((await request('search', search, tokenB, originB)).status, 200);
    assert.equal((await (await request('search', { ...search, courseId: '24' })).json()).hits.length, 1);

    const race = await Promise.all([request('index', { ...record, ...missing }), request('revoke', { ...course, ...missing })]);
    assert.ok([200, 409].includes(race[0].status));
    assert.equal(race[1].status, 200);
    assert.deepEqual(await (await request('search', { ...search, allowed: [missing] })).json(),
        { status: 'index_unavailable', hits: [] });
    await api.stop();
    api = await start();
    assert.equal(await installationIdentity(api.url, tokenA), originA);
    assert.equal((await request('index', record)).status, 409);
    assert.equal((await request('index', { ...record, ...missing })).status, 409);
    assert.equal((await request('index', { ...record, publicationId: 33 })).status, 200);
});

test('installation identity fences writes and survives credential rotation and restarts', async (t) => {
    const { jobs, start } = await fixture(t);
    const api = await start();
    const otherDatabase = await fixture(t);
    const otherApi = await otherDatabase.start();
    t.after(otherApi.stop);
    const submit = (url: string, installationId: string, token = tokenA) => fetch(url, {
        method: 'POST',
        headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json', 'Idempotency-Key': 'same-key',
            'X-Rayesh-Installation-Id': installationId },
        body: JSON.stringify(sample),
    });
    const erase = (url: string, installationId?: string, token = tokenA) => fetch(`${url}/erasure`, {
        method: 'POST',
        headers: { Authorization: `Bearer ${token}`, 'Idempotency-Key': 'same-key',
            ...(installationId ? { 'X-Rayesh-Installation-Id': installationId } : {}) },
    });
    let identity: string;
    try {
        assert.equal((await fetch(api.url.replace('/jobs', '/identity'))).status, 401);
        identity = await installationIdentity(api.url, tokenA);
        const otherIdentity = await installationIdentity(api.url, tokenB);
        const copiedCredential = await installationIdentity(otherApi.url, tokenA);
        assert.notEqual(otherIdentity, identity);
        assert.notEqual(copiedCredential, identity);
        const created = await submit(api.url, identity);
        assert.equal(created.status, 201);
        const { id } = await created.json();
        for (const response of [await erase(api.url, otherIdentity), await erase(otherApi.url, identity),
            await submit(api.url, otherIdentity), await submit(otherApi.url, identity)]) {
            assert.equal(response.status, 409);
            assert.deepEqual(await response.json(), { error: 'installation_identity_mismatch' });
        }
        const missing = await erase(api.url);
        assert.equal(missing.status, 400);
        assert.deepEqual(await missing.json(), { error: 'installation_identity_required' });
        assert.equal((await jobs.status('alpha', id)).status, 'queued');
        assert.equal((await submit(otherApi.url, copiedCredential)).status, 201);
    } finally {
        await api.stop();
    }
    const rotated = 'different-synthetic-installation-credential';
    const restart = await start(undefined, { ...installations, alpha: rotated });
    t.after(restart.stop);
    assert.equal(await installationIdentity(restart.url, rotated), identity);
    assert.equal((await erase(restart.url, identity, tokenA)).status, 401);
    assert.deepEqual(await (await erase(restart.url, identity, rotated)).json(), { status: 'erased' });
});

test('installation-scoped erasure removes processing copies and keeps only bounded admission accounting', async (t) => {
    const policy = { installations: { alpha: { courses: { 23: 3 } } } };
    const { jobs, pool, start, storedIntent } = await fixture(t, policy);
    const api = await start();
    t.after(api.stop);
    const identity = { [tokenA]: await installationIdentity(api.url, tokenA), [tokenB]: await installationIdentity(api.url, tokenB) };
    const submit = (key: string, token = tokenA) => fetch(api.url, {
        method: 'POST',
        headers: { Authorization: `Bearer ${token}`, 'Idempotency-Key': key, 'Content-Type': 'application/json' },
        body: JSON.stringify({ ...sample, intent: { text: 'synthetic input awaiting removal' } }),
    });
    const erase = (key: string, token?: string) => fetch(`${api.url}/erasure`, {
        method: 'POST',
        headers: token ? { Authorization: `Bearer ${token}`, 'Idempotency-Key': key,
            'X-Rayesh-Installation-Id': identity[token as keyof typeof identity] } : { 'Idempotency-Key': key },
    });
    const erased = async (key: string, token = tokenA) => {
        const reply = await erase(key, token);
        assert.equal(reply.status, 200);
        assert.deepEqual(await reply.json(), { status: 'erased' });
    };
    const unreadable = async (id: string) => {
        const response = await fetch(`${api.url}/${id}`, { headers: { Authorization: `Bearer ${tokenA}` } });
        assert.equal(response.status, 404);
        assert.equal(await storedIntent(id), undefined);
    };
    const lateReplay = async (key: string) => {
        const response = await submit(key);
        assert.equal(response.status, 409);
        assert.deepEqual(await response.json(), { error: 'idempotency_erased' });
    };
    assert.equal((await erase('no-credential')).status, 401);
    await erased('absent');
    await lateReplay('absent');

    const running = await (await submit('synthetic-running-key')).json();
    const claims = await jobs.claim('quiz', 60_000);
    assert.equal(claims?.id, running.id);
    await erased('synthetic-running-key', tokenB);
    assert.equal((await jobs.status('alpha', running.id)).status, 'running');
    await erased('synthetic-running-key');
    await erased('synthetic-running-key');
    await unreadable(running.id);
    await lateReplay('synthetic-running-key');
    assert.equal(await jobs.renew(running.id, claims!.token, 60_000), false);
    assert.equal(await jobs.complete(running.id, claims!.token, { text: 'discard late worker output' }), false);

    const failed = await (await submit('synthetic-terminal-key')).json();
    const terminalClaim = await jobs.claim('quiz', 60_000);
    assert.equal(await jobs.fail(failed.id, terminalClaim!.token, false, 0, { text: 'synthetic terminal result' }), true);
    assert.deepEqual((await jobs.operations('alpha')).failures.map((entry) => entry.jobId), [failed.id]);
    await erased('synthetic-terminal-key');
    await unreadable(failed.id);
    const queued = await (await submit('synthetic-queued-key')).json();
    await erased('synthetic-queued-key');
    await unreadable(queued.id);
    assert.equal(await jobs.claim('quiz', 60_000), null);
    const metrics = (await jobs.operations('alpha', '23')).workloads[0];
    assert.equal(metrics.admitted24h, 3);
    assert.equal(metrics.attempts24h, 0);
    assert.equal(metrics.failed24h, 0);
    assert.deepEqual((await jobs.operations('alpha')).failures, []);
    assert.equal((await submit('still-daily-limited')).status, 429);

    const counts = await pool.query('SELECT admitted, to_jsonb(processing_erased_admissions) AS bucket FROM processing_erased_admissions');
    assert.equal(counts.rows.reduce((total, row) => total + row.admitted, 0), 3);
    assert.deepEqual(Object.keys(counts.rows[0].bucket).sort(), ['admitted', 'course_id', 'expires_at', 'installation', 'workload']);
    const tombstones = await pool.query('SELECT key_digest FROM processing_erasures');
    assert.ok(tombstones.rows.every((row) => /^[\da-f]{64}$/.test(row.key_digest)));
    await pool.query("UPDATE processing_erased_admissions SET expires_at = clock_timestamp() - interval '1 minute'");
    await pool.query("UPDATE processing_erasures SET expires_at = clock_timestamp() - interval '1 minute'");
    await jobs.pruneErasureMetadata();
    assert.equal((await pool.query('SELECT 1 FROM processing_erased_admissions')).rowCount, 0);
    assert.equal((await pool.query('SELECT 1 FROM processing_erasures')).rowCount, 0);
    assert.equal((await submit('synthetic-running-key')).status, 201);
});

test('erasure races admission under the same key and takes precedence over an absent cancellation', async (t) => {
    const { jobs, start } = await fixture(t);
    const api = await start();
    t.after(api.stop);
    const identity = await installationIdentity(api.url, tokenA);
    await jobs.cancelByKey('alpha', 'previous-cancellation');
    const request = (key: string, erase: boolean) => fetch(api.url + (erase ? '/erasure' : ''), {
        method: 'POST',
        headers: { Authorization: `Bearer ${tokenA}`, 'Idempotency-Key': key, 'Content-Type': 'application/json',
            'X-Rayesh-Installation-Id': identity },
        body: erase ? undefined : JSON.stringify(sample),
    });
    assert.equal((await request('previous-cancellation', true)).status, 200);
    assert.deepEqual(await (await request('previous-cancellation', false)).json(), { error: 'idempotency_erased' });
    for (let index = 0; index < 8; index++) {
        const key = `concurrent-${index}`;
        const [created, erased] = await Promise.all([request(key, false), request(key, true)]);
        assert.equal(erased.status, 200);
        assert.ok([201, 409].includes(created.status));
        if (created.status === 201) {
            const { id } = await created.json();
            await assert.rejects(jobs.status('alpha', id), { code: 'job_not_found' });
        }
        assert.deepEqual(await (await request(key, false)).json(), { error: 'idempotency_erased' });
    }
});

test('daily ceiling inheritance and redacted operations stay within the authenticated installation', async (t) => {
    const { jobs, start } = await fixture(t, {
        service: 3,
        installations: { alpha: { limit: 2, courses: { 23: 1, 24: 6 } }, beta: { limit: 6 } },
    });
    const api = await start({ workloads: new Set(['quiz']) });
    t.after(api.stop);
    const operations = (token?: string, query = '') => fetch(api.url.replace('/jobs', '/operations') + query, {
        headers: token ? { Authorization: `Bearer ${token}` } : {},
    });
    const submission = (token: string, courseId: string, key: string, workload = 'quiz') => fetch(api.url, {
        method: 'POST',
        headers: { Authorization: `Bearer ${token}`, 'Idempotency-Key': key, 'Content-Type': 'application/json' },
        body: JSON.stringify({ workload, courseId, intent: { text: 'private synthetic lecture marker' } }),
    });
    assert.equal((await operations()).status, 401);
    assert.equal((await operations(tokenA, '?courseId=23&courseId=24')).status, 400);
    const first = await submission(tokenA, '23', 'private-key-a');
    assert.equal(first.status, 201);
    const { id } = await first.json();
    assert.equal(await runQuizJob(jobs), true);
    assert.equal((await submission(tokenA, '23', 'private-key-a')).status, 200);
    assert.equal((await submission(tokenA, '23', 'duplicate-at-cap')).status, 429);
    assert.equal((await submission(tokenA, '24', 'next-course')).status, 201);
    assert.equal((await submission(tokenA, '24', 'next-course-at-installation-cap')).status, 429);
    assert.equal((await submission(tokenB, '23', 'other-installation')).status, 201);
    assert.equal((await submission(tokenB, '24', 'service-cap')).status, 429);
    assert.equal((await submission(tokenA, '23', 'other-provider-pool', 'media')).status, 422);

    const scoped = await operations(tokenA, '?courseId=23');
    assert.equal(scoped.status, 200);
    const raw = await scoped.text();
    for (const secret of ['private synthetic lecture marker', 'private-key-a', 'authorization', tokenA, 'intent', 'result']) {
        assert.ok(!raw.includes(secret));
    }
    const report = JSON.parse(raw);
    assert.deepEqual(report.enabledWorkloads, ['quiz']);
    assert.equal(report.workloads[0].admitted24h, 1);
    assert.equal(report.workloads[0].attempts24h, 1);
    assert.equal(report.workloads[0].admissionLimit24h, 1);
    assert.equal(report.workloads[0].quotaRejections24h, 1);
    assert.ok(report.workloads[0].inputBytes24h > 0);
    assert.deepEqual(report.failures, [{ jobId: id, courseId: '23', workload: 'quiz', attempt: 1, code: 'invalid_source' }]);
    const all = await (await operations(tokenA)).json();
    assert.equal(all.workloads[0].admitted24h, 2);
    assert.equal(all.workloads[0].admissionLimit24h, 2);
    assert.equal(all.workloads[0].queued, 1);
    const other = await (await operations(tokenB)).json();
    assert.equal(other.workloads[0].admitted24h, 1);
    assert.deepEqual(other.failures, []);
});

test('one authorized installation submits a durable job and sees its status after an API restart', async (t) => {
    const { start } = await fixture(t);
    const first = await start();
    let id: string;
    try {
        const denied = await fetch(first.url, { method: 'POST' });
        assert.equal(denied.status, 401);
        const created = await fetch(first.url, {
            method: 'POST',
            headers: { Authorization: `Bearer ${tokenA}`, 'Idempotency-Key': 'first', 'Content-Type': 'application/json' },
            body: JSON.stringify(sample),
        });
        assert.equal(created.status, 201);
        const body = await created.json();
        assert.equal(body.status, 'queued');
        id = body.id;
        assert.match(id, /^[a-f0-9-]{36}$/);
    } finally {
        await first.stop();
    }

    const second = await start();
    try {
        const other = await fetch(`${second.url}/${id}`, { headers: { Authorization: `Bearer ${tokenB}` } });
        assert.equal(other.status, 404);
        const owned = await fetch(`${second.url}/${id}`, { headers: { Authorization: `Bearer ${tokenA}` } });
        assert.equal(owned.status, 200);
        assert.equal((await owned.json()).status, 'queued');
    } finally {
        await second.stop();
    }
});

test('the detached local quiz worker reconciles a valid exact Source Revision and rejects a hash mismatch', async (t) => {
    const { jobs, start, storedIntent } = await fixture(t);
    const api = await start({ workloads: new Set(['quiz']) });
    t.after(api.stop);
    const text = 'آزمون\nExample\n';
    const fingerprint = createHash('sha256').update(text, 'utf8').digest('hex');
    const submit = (key: string, workload: string, sourceText: string) => fetch(api.url, {
        method: 'POST',
        headers: { Authorization: `Bearer ${tokenA}`, 'Idempotency-Key': key, 'Content-Type': 'application/json' },
        body: JSON.stringify({
            workload, courseId: '23', intent: { kind: 'quiz_probe', sourceRevisionId: 7, fingerprint, text: sourceText },
        }),
    });
    const receipt = async (id: string) => (await fetch(`${api.url}/${id}`, {
        headers: { Authorization: `Bearer ${tokenA}` },
    })).json();

    assert.equal((await submit('disabled-kind', 'media', text)).status, 422);
    const valid = await submit('exact-revision', 'quiz', text);
    assert.equal(valid.status, 201);
    const queued = await valid.json();
    assert.equal(queued.status, 'queued');
    assert.equal(await runQuizJob(jobs), true);
    assert.deepEqual(await receipt(queued.id), {
        id: queued.id, courseId: '23', workload: 'quiz', status: 'succeeded', attempt: 1,
        result: { kind: 'quiz_probe', sourceRevisionId: 7, fingerprint },
    });
    assert.deepEqual(await storedIntent(queued.id), {});
    const retry = await submit('exact-revision', 'quiz', text);
    assert.equal(retry.status, 200);
    assert.deepEqual(await retry.json(), await receipt(queued.id));

    const mismatch = await submit('mismatch', 'quiz', text.trim());
    assert.equal(mismatch.status, 201);
    const rejected = await mismatch.json();
    assert.equal(await runQuizJob(jobs), true);
    assert.deepEqual(await receipt(rejected.id), {
        id: rejected.id, courseId: '23', workload: 'quiz', status: 'failed', attempt: 1, result: null,
    });
    assert.deepEqual(await storedIntent(rejected.id), {});
    assert.equal(await runQuizJob(jobs), false);
});

test('represents valid Unicode and rejects unsupported JSON before accepting an idempotency key', async (t) => {
    const { start } = await fixture(t);
    const api = await start();
    t.after(api.stop);
    const request = (body: string | Uint8Array<ArrayBuffer>) => fetch(api.url, {
        method: 'POST',
        headers: { Authorization: `Bearer ${tokenA}`, 'Idempotency-Key': 'valid-once', 'Content-Type': 'application/json' },
        body,
    });
    const prefix = '{"courseId":"23","workload":"quiz","intent":';
    for (const intent of [
        '{"number":1e400}',
        '{"text":"\\u0000"}',
        '{"\\ud800":"invalid property"}',
        '{"text":"\\udc00"}',
        '{"nested":' + '['.repeat(40) + '1' + ']'.repeat(40) + '}',
    ]) {
        const denied = await request(prefix + intent + '}');
        assert.equal(denied.status, 400);
        assert.deepEqual(await denied.json(), { error: 'invalid_job' });
    }

    const invalidUtf8 = new Uint8Array([
        ...Buffer.from(prefix + '{"text":"'), 0xc3, 0x28, ...Buffer.from('"}}'),
    ]);
    const denied = await request(invalidUtf8);
    assert.equal(denied.status, 400);
    assert.deepEqual(await denied.json(), { error: 'invalid_json' });

    const accepted = await request(prefix + '{"text":"🧪 و فارسی","nested":[{"number":12.5}]}}');
    assert.equal(accepted.status, 201);
});

test('a quiz draft returns selected native types and exact source evidence or a safe failure', async (t) => {
    const { jobs, start, storedIntent } = await fixture(t);
    const api = await start({ workloads: new Set(['quiz']) });
    t.after(api.stop);
    const source = [
        'Atom: the smallest ordinary unit of a chemical element.',
        'Proton: a positively charged particle.',
        'Neutron: a particle with no electric charge.',
        '',
        '۱. Read the observations.',
        '۲. Compare the measurements.',
        '۳. Record the hypothesis.',
    ].join('\r\n');
    const fingerprint = createHash('sha256').update(source).digest('hex');
    const types = ['multichoice', 'truefalse', 'shortanswer', 'essay', 'match', 'ordering'];
    const run = async (key: string, input: object) => {
        const accepted = await fetch(api.url, {
            method: 'POST',
            headers: { Authorization: `Bearer ${tokenA}`, 'Idempotency-Key': key, 'Content-Type': 'application/json' },
            body: JSON.stringify({
                workload: 'quiz', courseId: '23', intent: {
                    kind: 'quiz_draft', sourceRevisionId: 7, fingerprint, text: source,
                    language: 'fa', count: types.length, types, objective: 'chemical elements', ...input,
                },
            }),
        });
        assert.equal(accepted.status, 201);
        const queued = await accepted.json();
        assert.equal(await runQuizJob(jobs), true);
        assert.deepEqual(await storedIntent(queued.id), {});
        return jobs.status('alpha', queued.id);
    };

    const job = await run('draft', {});
    assert.equal(job.status, 'succeeded');
    assert.deepEqual(job.result, (await run('same-source-draft', {})).result);
    const draft = job.result as {
        kind: string; language: string; fingerprint: string; sourceRevisionId: number;
        coverage: { totalBytes: number; processedBytes: number };
        questions: Array<{
            name: string; qtype: string; mark: number; defaultmark: number;
            questiontext: string; evidence: { sourceRevisionId: number; quote: string };
            answers?: Array<{ iscorrect: boolean }>; acceptedanswers?: string[];
            correctanswer?: boolean; rubric?: string; pairs?: unknown[]; items?: string[];
        }>;
    };
    assert.equal(draft.kind, 'quiz_draft');
    assert.equal(draft.sourceRevisionId, 7);
    assert.equal(draft.fingerprint, fingerprint);
    assert.equal(draft.language, 'fa');
    assert.deepEqual(draft.coverage, { processedBytes: Buffer.byteLength(source), totalBytes: Buffer.byteLength(source) });
    assert.deepEqual(draft.questions.map((question) => question.qtype), types);
    for (const question of draft.questions) {
        assert.match(question.name, /[\u0600-\u06ff]/u);
        assert.equal(question.mark, 1);
        assert.equal(question.defaultmark, 1);
        assert.equal(question.evidence.sourceRevisionId, 7);
        assert.ok(question.evidence.quote.length > 10 && source.includes(question.evidence.quote));
    }
    assert.equal(draft.questions[0].answers?.filter((answer) => answer.iscorrect).length, 1);
    assert.equal(typeof draft.questions[1].correctanswer, 'boolean');
    assert.ok(draft.questions[2].acceptedanswers?.length);
    assert.ok(draft.questions[3].rubric);
    assert.equal(draft.questions[4].pairs?.length, 3);
    assert.deepEqual(draft.questions[5].items, ['Read the observations.', 'Compare the measurements.', 'Record the hypothesis.']);
    const english = await run('english', { language: 'en', count: 1, types: ['essay'] });
    assert.equal(english.status, 'succeeded');
    assert.equal((english.result as typeof draft).questions[0].name, 'Question 1');
    const extendedObjective = 'آموزش '.repeat(250);
    const originalVariant = await run('variant-default', { count: 1, types: ['essay'], objective: extendedObjective });
    const variantOne = { count: 1, types: ['essay'], objective: extendedObjective, variant: 1 };
    const rotatedVariant = await run('variant-one', variantOne);
    assert.equal(originalVariant.status, 'succeeded');
    assert.equal(rotatedVariant.status, 'succeeded');
    assert.notEqual((rotatedVariant.result as typeof draft).questions[0].evidence.quote,
        (originalVariant.result as typeof draft).questions[0].evidence.quote);
    assert.deepEqual(rotatedVariant.result, (await run('variant-one-repeat', variantOne)).result);
    const overlong = 'الف'.repeat(300);
    const partialText = source + '\n' + overlong;
    const partial = await run('partial-coverage', {
        count: 1, types: ['essay'], text: partialText,
        fingerprint: createHash('sha256').update(partialText).digest('hex'),
    });
    assert.equal(partial.status, 'succeeded');
    assert.deepEqual((partial.result as typeof draft).coverage, {
        totalBytes: Buffer.byteLength(partialText), processedBytes: Buffer.byteLength(source + '\n'),
    });

    const shortSource = 'An isolated sentence.';
    const failures: Array<[string, object]> = [
        ['invalid_source', { fingerprint: '0'.repeat(64) }],
        ['unsupported_type', { types: ['unavailable'] }],
        ['invalid_configuration', { variant: -1 }],
        ['insufficient_evidence', {
            types: ['ordering'], count: 1, text: shortSource,
            fingerprint: createHash('sha256').update(shortSource).digest('hex'),
        }],
    ];
    for (const [code, input] of failures) {
        const failed = await run(code, input);
        assert.equal(failed.status, 'failed');
        assert.deepEqual(failed.result, { kind: 'quiz_draft_error', code });
    }
});

test('workers claiming concurrently cannot own the same job, and an expired Attempt cannot complete', async (t) => {
    const { jobs } = await fixture(t);
    const { job } = await jobs.submit('alpha', 'lease', { ...sample, workload: 'quiz' });

    const claims = await Promise.all([jobs.claim('quiz', 250), jobs.claim('quiz', 250), jobs.claim('quiz', 250)]);
    const claimed = claims.filter((claim) => claim !== null);
    assert.equal(claimed.length, 1);
    const original = claimed[0];
    assert.equal(original.id, job.id);
    assert.equal(original.attempt, 1);
    assert.equal(await jobs.renew(job.id, original.token, 250), true);

    await delay(350);
    assert.equal(await jobs.renew(job.id, original.token, 250), false);
    assert.equal(await jobs.complete(job.id, original.token, { candidate: 'late' }), false);
    const replacement = await jobs.claim('quiz', 5000);
    assert.ok(replacement);
    assert.equal(replacement.id, job.id);
    assert.equal(replacement.attempt, 2);
    assert.notEqual(replacement.token, original.token);
    assert.equal(await jobs.complete(job.id, original.token, { candidate: 'stale' }), false);
    assert.equal(await jobs.complete(job.id, replacement.token, { candidate: 'accepted' }), true);
    assert.deepEqual(await jobs.status('alpha', job.id), {
        id: job.id, courseId: '23', workload: 'quiz', status: 'succeeded', attempt: 2, result: { candidate: 'accepted' },
    });
});

test('duplicate submissions reconcile to one job and cancellation fences an in-flight Attempt', async (t) => {
    const { jobs, start, storedIntent } = await fixture(t);
    const api = await start();
    t.after(api.stop);
    const submit = (body: object) => fetch(api.url, {
        method: 'POST',
        headers: { Authorization: `Bearer ${tokenA}`, 'Idempotency-Key': 'same-key', 'Content-Type': 'application/json' },
        body: JSON.stringify(body),
    });

    const first = { ...sample, intent: { source: 'fixed', limit: 6 } };
    const second = { ...sample, intent: { limit: 6, source: 'fixed' } };
    const responses = await Promise.all([submit(first), submit(second), submit(first)]);
    assert.deepEqual(responses.map((response) => response.status).sort(), [200, 200, 201]);
    const records = await Promise.all(responses.map((response) => response.json()));
    assert.equal(new Set(records.map((record) => record.id)).size, 1);
    const id = records[0].id;
    const conflict = await submit({ ...sample, intent: { source: 'different' } });
    assert.equal(conflict.status, 409);

    const running = await jobs.claim('quiz', 5000);
    assert.ok(running);
    const cancel = (token: string) => fetch(`${api.url}/${id}/cancellation`, {
        method: 'POST', headers: { Authorization: `Bearer ${token}` },
    });
    assert.equal((await cancel(tokenB)).status, 404);
    const cancelled = await cancel(tokenA);
    assert.equal(cancelled.status, 200);
    assert.equal((await cancelled.json()).status, 'cancelled');
    assert.equal((await cancel(tokenA)).status, 200);
    assert.equal(await jobs.complete(id, running.token, { candidate: 'late' }), false);
    assert.deepEqual(await storedIntent(id), {});
    assert.equal(await jobs.claim('quiz', 5000), null);
});

test('cancellation by submission key survives a lost receipt and races delayed submissions', async (t) => {
    const { jobs, start, storedIntent } = await fixture(t);
    const api = await start();
    t.after(api.stop);
    const submit = (key: string, token = tokenA) => fetch(api.url, {
        method: 'POST',
        headers: { Authorization: `Bearer ${token}`, 'Idempotency-Key': key, 'Content-Type': 'application/json' },
        body: JSON.stringify(sample),
    });
    const cancel = (key: string, token = tokenA) => fetch(api.url + '/cancellation', {
        method: 'POST',
        headers: { Authorization: `Bearer ${token}`, 'Idempotency-Key': key },
    });

    const cancelledFirst = await cancel('lost-request');
    assert.equal(cancelledFirst.status, 200);
    assert.deepEqual(await cancelledFirst.json(), { status: 'cancelled' });
    const tooLate = await submit('lost-request');
    assert.equal(tooLate.status, 409);
    assert.deepEqual(await tooLate.json(), { error: 'idempotency_cancelled' });
    assert.equal((await submit('lost-request', tokenB)).status, 201);

    const lostReceipt = await submit('lost-response');
    const lostId = (await lostReceipt.json()).id;
    const accepted = await cancel('lost-response');
    assert.equal(accepted.status, 200);
    assert.equal((await accepted.json()).id, lostId);
    assert.equal((await jobs.status('alpha', lostId)).status, 'cancelled');
    assert.deepEqual(await storedIntent(lostId), {});

    const [submission, cancellation] = await Promise.all([submit('race'), cancel('race')]);
    assert.equal(cancellation.status, 200);
    const cancelled = await cancellation.json();
    assert.equal(cancelled.status, 'cancelled');
    const replay = await submit('race');
    if (submission.status === 201) {
        assert.equal(replay.status, 200);
        assert.equal((await replay.json()).id, cancelled.id);
        assert.equal((await jobs.status('alpha', cancelled.id)).status, 'cancelled');
    } else {
        assert.equal(submission.status, 409);
        assert.equal(replay.status, 409);
        assert.deepEqual(await replay.json(), { error: 'idempotency_cancelled' });
    }

    await submit('completed');
    const claims = [await jobs.claim('quiz', 5000), await jobs.claim('quiz', 5000)];
    for (const claim of claims) {
        assert.ok(claim);
        await jobs.complete(claim.id, claim.token, { candidate: 'fixture' });
    }
    assert.equal((await cancel('completed')).status, 409);
});

test('cancellation quota preserves active keys and releases capacity when a key expires', async (t) => {
    const { jobs, expireCancellation } = await fixture(t);
    for (let index = 0; index < 256; index++) {
        assert.deepEqual(await jobs.cancelByKey('alpha', `cancel-${index}`), { status: 'cancelled' });
    }
    await assert.rejects(jobs.cancelByKey('alpha', 'oversubscribed'), { code: 'cancellation_limit_reached' });
    assert.deepEqual(await jobs.cancelByKey('alpha', 'cancel-0'), { status: 'cancelled' });
    await assert.rejects(jobs.submit('alpha', 'cancel-0', { ...sample, workload: 'quiz' }), {
        code: 'idempotency_cancelled',
    });
    assert.deepEqual(await jobs.cancelByKey('beta', 'oversubscribed'), { status: 'cancelled' });
    await expireCancellation('alpha', 'cancel-0');
    assert.deepEqual(await jobs.cancelByKey('alpha', 'replacement'), { status: 'cancelled' });
    assert.equal((await jobs.submit('alpha', 'cancel-0', { ...sample, workload: 'quiz' })).created, true);
});

test('retry budget is durable and media work cannot consume quiz worker capacity', async (t) => {
    const { jobs, storedIntent } = await fixture(t);
    const media = (await jobs.submit('alpha', 'media', { ...sample, workload: 'media' })).job;
    assert.equal(await jobs.claim('quiz', 5000), null);
    const quiz = (await jobs.submit('alpha', 'quiz', { ...sample, workload: 'quiz' })).job;
    const [mediaAttempt, quizAttempt] = await Promise.all([jobs.claim('media', 5000), jobs.claim('quiz', 5000)]);
    assert.ok(mediaAttempt && quizAttempt);
    assert.equal(quizAttempt.id, quiz.id);
    assert.equal(mediaAttempt.id, media.id);
    assert.equal(await jobs.fail(quiz.id, quizAttempt.token, false, 0), true);
    assert.equal((await jobs.status('alpha', quiz.id)).status, 'failed');
    assert.deepEqual(await storedIntent(quiz.id), {});

    assert.equal(await jobs.fail(media.id, mediaAttempt.token, true, 250), true);
    assert.equal(await jobs.claim('media', 5000), null);
    await delay(350);
    const second = await jobs.claim('media', 5000);
    assert.ok(second);
    assert.equal(second.attempt, 2);
    assert.equal(await jobs.fail(media.id, second.token, true, 0), true);
    const last = await jobs.claim('media', 100);
    assert.ok(last);
    assert.equal(last.attempt, 3);
    await delay(150);
    assert.equal(await jobs.claim('media', 5000), null);
    assert.equal((await jobs.status('alpha', media.id)).status, 'failed');
    assert.deepEqual(await storedIntent(media.id), {});
});

test('media quota caps privately stored recordings without consuming quiz or assistance slots', async (t) => {
    const { jobs, pool } = await fixture(t);
    const wav = fixtureWav(1);
    const fingerprint = createHash('sha256').update(wav).digest('hex');
    const submit = (installation: string, key: string, course: string) => jobs.submitMedia(installation, key, course, {
        kind: 'transcript_request', sourceRevisionId: 61, fingerprint, language: 'fa', requestedRange: { startMs: 0, endMs: 1000 },
    }, wav);

    const course = await Promise.allSettled(Array.from({ length: 3 }, (_, index) => submit('alpha', `course-${index}`, '23')));
    const accepted = course.filter((item) => item.status === 'fulfilled');
    const rejected = course.filter((item) => item.status === 'rejected');
    assert.equal(accepted.length, 2);
    assert.deepEqual(rejected.map((item) => item.reason.code), ['queue_limit_reached']);
    const retryKey = `course-${course.indexOf(accepted[0])}`;
    assert.deepEqual(await submit('alpha', retryKey, '23'), { created: false, job: accepted[0].value.job });
    for (const installation of ['alpha', 'beta']) {
        for (const courseId of installation === 'alpha' ? ['24', '25'] : ['23', '24', '25']) {
            await Promise.all([submit(installation, `first-${courseId}`, courseId), submit(installation, `second-${courseId}`, courseId)]);
        }
    }
    await assert.rejects(submit('alpha', 'installation-over', '26'), { code: 'queue_limit_reached' });
    await assert.rejects(submit('gamma', 'global-over', '26'), { code: 'queue_limit_reached' });
    assert.equal((await pool.query('SELECT count(*)::int AS copies FROM processing_job_media')).rows[0].copies, 12);

    const quiz = (await jobs.submit('alpha', 'quiz-with-media', { ...sample, workload: 'quiz' })).job;
    const assistance = (await jobs.submit('alpha', 'assistance-with-media', { ...sample, workload: 'assistance' })).job;
    assert.equal((await jobs.claim('quiz', 5000))?.id, quiz.id);
    assert.equal((await jobs.claim('assistance', 5000))?.id, assistance.id);
    await jobs.cancel('alpha', accepted[0].value.job.id);
    assert.equal((await submit('gamma', 'new-with-capacity', '26')).created, true);
});

test('authenticated quiz and knowledge requests finish while the same course has a full media queue', async (t) => {
    const { jobs, start, pool, schema } = await fixture(t);
    const wav = fixtureWav(1);
    const fingerprint = createHash('sha256').update(wav).digest('hex');
    const api = await start({ workloads: new Set(['quiz', 'media']),
        mediaRecordings: new Map([[fingerprint, { bytes: wav.length, durationMs: 1000 }]]) });
    t.after(api.stop);
    const originA = await installationIdentity(api.url, tokenA);
    const originB = await installationIdentity(api.url, tokenB);
    const auth = { Authorization: `Bearer ${tokenA}`, 'X-Rayesh-Installation-Id': originA };
    const jsonHeaders = { ...auth, 'Content-Type': 'application/json' };
    const knowledge = (action: 'index' | 'search', body: unknown, headers = jsonHeaders) =>
        fetch(api.url.replace('/jobs', `/knowledge/${action}`), {
            method: 'POST', headers, body: JSON.stringify(body),
        });
    const courseId = '23';
    const allowed = { publicationId: 31, artifactRevisionId: 51, sourceRevisionId: 71, fingerprint: 'a'.repeat(64) };
    const segment = { startMs: 0, endMs: 1000, language: 'fa' as const, text: 'مشتق تابع and gradient descent' };
    const alternate = { ...allowed, publicationId: 32 };
    const privateSegment = { ...segment, text: 'مشتق تابع and gradient descent private-marker' };
    const index = { courseId, ...allowed, segments: [segment] };
    const originBHeaders = { ...jsonHeaders, Authorization: `Bearer ${tokenB}`, 'X-Rayesh-Installation-Id': originB };
    const seeded = await Promise.all([
        knowledge('index', index),
        knowledge('index', { ...index, ...alternate, segments: [privateSegment] }),
        knowledge('index', { ...index, courseId: '24', segments: [privateSegment] }),
    ]);
    assert.deepEqual(seeded.map(({ status }) => status), [200, 200, 200]);

    const enqueueMedia = (index: number) => fetch(api.url + '/media', {
        method: 'POST', body: new Uint8Array(wav), headers: {
            ...auth, 'Content-Type': 'audio/wav', 'Idempotency-Key': `mixed-media-${index}`,
            'X-Rayesh-Course-Id': courseId, 'X-Rayesh-Source-Revision': `${61 + index}`,
            'X-Rayesh-Source-Sha256': fingerprint, 'X-Rayesh-Range-Start-Ms': '0', 'X-Rayesh-Range-End-Ms': '1000',
            'X-Rayesh-Language': 'fa',
        },
    });
    // Keep the separate media worker stopped while the quiz worker and knowledge API run.
    const acceptedMedia = [await enqueueMedia(0), await enqueueMedia(1)];
    assert.deepEqual(acceptedMedia.map(({ status }) => status), [201, 201]);
    const mediaReceipts = await Promise.all(acceptedMedia.map((response) => response.json()));

    const url = new URL(database!);
    url.searchParams.set('options', `-c search_path=${schema}`);
    const worker = spawn(process.execPath, [fileURLToPath(new URL('../src/worker.ts', import.meta.url)), 'quiz'], {
        env: { ...process.env, RAYESH_DATABASE_URL: url.href, RAYESH_ENABLE_SYNTHETIC_QUIZ_WORKER: '1' },
        stdio: ['ignore', 'pipe', 'ignore'], windowsHide: true,
    });
    const exited = once(worker, 'exit');
    t.after(async () => {
        worker.kill();
        await exited;
    });
    const workerReady = await Promise.race([
        once(worker.stdout!, 'data').then(() => true),
        exited.then(() => false),
        delay(5000, false, { ref: false }),
    ]);
    assert.equal(workerReady, true);

    const source = 'Gradient descent: an optimization method that follows the negative gradient.';
    const sourceHash = createHash('sha256').update(source).digest('hex');
    const requestQuiz = (index: number) => fetch(api.url, {
        method: 'POST', headers: { ...jsonHeaders, 'Idempotency-Key': `mixed-quiz-${index}` },
        body: JSON.stringify({ workload: 'quiz', courseId, intent: {
            kind: 'quiz_draft', sourceRevisionId: 71, fingerprint: sourceHash, text: source,
            language: 'en', count: 1, types: ['multichoice'], objective: 'optimization',
        } }),
    });
    const requestSearch = { courseId, allowed: [allowed], query: 'مشتق تابع gradient descent', limit: 1 };
    const status = async (id: string) => {
        const reply = await fetch(`${api.url}/${id}`, { headers: auth });
        assert.equal(reply.status, 200);
        return reply.json();
    };
    const began = performance.now();
    const timedSearch = async () => {
        const requested = performance.now();
        const response = await knowledge('search', requestSearch);
        assert.equal(response.status, 200);
        assert.deepEqual(await response.json(), { status: 'ready', hits: [{ ...allowed, ...segment }] });
        return performance.now() - requested;
    };
    const [excessMedia, quizA, quizB, searchMs, excludedPublication, wrongCourse, wrongInstallation] = await Promise.all([
        enqueueMedia(2), requestQuiz(0), requestQuiz(1), timedSearch(),
        knowledge('search', { ...requestSearch, query: 'private-marker' }),
        knowledge('search', { ...requestSearch, courseId: '25' }),
        knowledge('search', requestSearch, originBHeaders),
    ]);
    assert.equal(excessMedia.status, 429);
    assert.deepEqual(await excessMedia.json(), { error: 'queue_limit_reached' });
    assert.equal(excludedPublication.status, 200);
    assert.deepEqual(await excludedPublication.json(), { status: 'ready', hits: [] });
    for (const denied of [wrongCourse, wrongInstallation]) {
        assert.equal(denied.status, 200);
        assert.deepEqual(await denied.json(), { status: 'index_unavailable', hits: [] });
    }
    assert.deepEqual([quizA.status, quizB.status], [201, 201]);
    const quizReceipts = await Promise.all([quizA.json(), quizB.json()]);
    let quizResults = await Promise.all(quizReceipts.map(({ id }) => status(id)));
    let completedSearches = 1;
    let maxSearchMs = searchMs;
    while (quizResults.some(({ status }) => status === 'queued' || status === 'running') && performance.now() - began < 5000) {
        await delay(50);
        const [results, currentSearchMs] = await Promise.all([
            Promise.all(quizReceipts.map(({ id }) => status(id))), timedSearch(),
        ]);
        quizResults = results;
        maxSearchMs = Math.max(maxSearchMs, currentSearchMs);
        completedSearches++;
    }
    const quizMs = performance.now() - began;
    for (const receipt of quizResults) {
        assert.equal(receipt.status, 'succeeded');
        assert.equal(receipt.attempt, 1);
        assert.equal(receipt.result.kind, 'quiz_draft');
        assert.equal(receipt.result.fingerprint, sourceHash);
        assert.equal(receipt.result.questions.length, 1);
    }
    const stillQueued = await Promise.all(mediaReceipts.map(({ id }) => status(id)));
    assert.deepEqual(stillQueued.map(({ status }) => status), ['queued', 'queued']);
    assert.equal((await pool.query('SELECT count(*)::int AS copies FROM processing_job_media')).rows[0].copies, 2);

    const recordings = new Map([[fingerprint, {
        bytes: wav.length, durationMs: 1000, segments: [{ ...segment, text: 'مشتق تابع' }],
    }]]);
    assert.equal(await runMediaJob(jobs, recordings), true);
    assert.equal(await runMediaJob(jobs, recordings), true);
    const mediaResults = await Promise.all(mediaReceipts.map(({ id }) => status(id)));
    assert.deepEqual(mediaResults.map(({ status }) => status), ['succeeded', 'succeeded']);
    assert.equal((await pool.query('SELECT count(*)::int AS copies FROM processing_job_media')).rows[0].copies, 0);
    t.diagnostic(`2 quiz drafts finished in ${Math.round(quizMs)} ms, ${completedSearches} authorized searches ` +
        `(${Math.round(maxSearchMs)} ms max), 2 media jobs drained and 0 private WAV copies remained.`);
});

test('recording retries and expired workers preserve only current media ownership', async (t) => {
    const { jobs, pool } = await fixture(t);
    const wav = fixtureWav(1);
    const recording = (await jobs.submitMedia('alpha', 'retention', '23', {
        kind: 'transcript_request', sourceRevisionId: 61, fingerprint: createHash('sha256').update(wav).digest('hex'),
        language: 'fa', requestedRange: { startMs: 0, endMs: 1000 },
    }, wav)).job;
    const failedProvider = await jobs.claim('media', 5000);
    assert.ok(failedProvider);
    assert.deepEqual(await jobs.loadMedia(recording.id, failedProvider.token), wav);
    const privateFailure = { kind: 'fixture_failure', detail: 'Never display synthetic provider error text.' };
    assert.equal(await jobs.fail(recording.id, failedProvider.token, true, 5000, privateFailure), true);
    assert.equal((await jobs.status('alpha', recording.id)).result, null);
    assert.equal(await jobs.loadMedia(recording.id, failedProvider.token), undefined);
    assert.equal((await jobs.operations('alpha')).workloads.find((row) => row.workload === 'media')?.awaitingRetry, 1);
    assert.equal(await jobs.claim('media', 5000), null);
    await pool.query("UPDATE processing_jobs SET available_at = clock_timestamp() - interval '1 second' WHERE id = $1", [recording.id]);

    const crashed = await jobs.claim('media', 5000);
    assert.ok(crashed);
    assert.equal(crashed.attempt, 2);
    await pool.query("UPDATE processing_jobs SET lease_until = clock_timestamp() - interval '1 second' WHERE id = $1", [recording.id]);
    assert.equal((await jobs.operations('alpha')).workloads.find((row) => row.workload === 'media')?.expiredLeases, 1);
    const replacement = await jobs.claim('media', 5000);
    assert.ok(replacement);
    assert.equal(replacement.attempt, 3);
    assert.equal(await jobs.complete(recording.id, crashed.token, { stale: 'fixture' }), false);
    assert.equal(await jobs.loadMedia(recording.id, crashed.token), undefined);
    assert.deepEqual(await jobs.loadMedia(recording.id, replacement.token), wav);

    assert.equal(await jobs.fail(recording.id, replacement.token, true, 0), true);
    assert.equal((await jobs.status('alpha', recording.id)).status, 'failed');
    assert.equal(await jobs.claim('media', 5000), null);
    assert.equal((await pool.query('SELECT 1 FROM processing_job_media WHERE id = $1', [recording.id])).rowCount, 0);
    const operations = await jobs.operations('alpha');
    assert.deepEqual(operations.failures, [{ jobId: recording.id, courseId: '23', workload: 'media', attempt: 3, code: 'worker_failed' }]);
    assert.ok(!JSON.stringify(operations).includes(privateFailure.detail));
});

test('a crashed detached media worker can hand its exact recording to a replacement', async (t) => {
    const { jobs, pool, schema } = await fixture(t);
    const directory = await mkdtemp(join(tmpdir(), 'rayesh-media-crash-'));
    t.after(() => rm(directory, { recursive: true, force: true }));
    const wav = fixtureWav(1);
    const fingerprint = createHash('sha256').update(wav).digest('hex');
    const intent = { kind: 'transcript_request', sourceRevisionId: 61, fingerprint,
        language: 'fa', requestedRange: { startMs: 0, endMs: 1000 } } as const;
    const manifest = join(directory, 'manifest.json');
    const segments = [{ startMs: 0, endMs: 1000, language: 'fa', text: 'مشتق تابع' }];
    await writeFile(manifest, JSON.stringify({ schemaVersion: 1,
        recordings: [{ sha256: fingerprint, bytes: wav.length, durationMs: 1000, segments }] }));
    const recording = (await jobs.submitMedia('alpha', 'worker-crash', '23', intent, wav)).job;
    await pool.query("UPDATE processing_jobs SET available_at = clock_timestamp() + interval '1 minute' WHERE id = $1", [recording.id]);
    const url = new URL(database!);
    url.searchParams.set('options', `-c search_path=${schema}`);
    const worker = spawn(process.execPath, [fileURLToPath(new URL('../src/worker.ts', import.meta.url)), 'media'], {
        env: { ...process.env, RAYESH_DATABASE_URL: url.href, RAYESH_ENABLE_SYNTHETIC_MEDIA_WORKER: '1',
            RAYESH_MEDIA_FIXTURE_MANIFEST: manifest }, stdio: ['ignore', 'pipe', 'ignore'], windowsHide: true,
    });
    const exited = once(worker, 'exit');
    const block = await pool.connect();
    try {
        // Wait for worker initialization, which creates objects in the same schema.
        await Promise.race([once(worker.stdout!, 'data'), exited, delay(5000, undefined, { ref: false })]);
        // Hold the WAV table while the worker claims jobs, so it cannot load its input.
        await block.query('BEGIN');
        await block.query('LOCK TABLE processing_job_media IN ACCESS EXCLUSIVE MODE');
        await pool.query("UPDATE processing_jobs SET available_at = clock_timestamp() WHERE id = $1", [recording.id]);
        let current = await jobs.status('alpha', recording.id);
        for (let poll = 0; poll < 32 && current.status === 'queued'; poll++) {
            await delay(50);
            current = await jobs.status('alpha', recording.id);
        }
        assert.equal(current.status, 'running');
        worker.kill('SIGKILL');
        const stopped = await Promise.race([exited, delay(5000, false, { ref: false })]);
        assert.ok(stopped, 'The fixture worker must actually exit.');
    } finally {
        if (worker.exitCode === null && worker.signalCode === null) {
            worker.kill('SIGKILL');
            await exited;
        }
        await block.query('ROLLBACK');
        block.release();
    }
    await pool.query("UPDATE processing_jobs SET lease_until = clock_timestamp() - interval '1 second' WHERE id = $1", [recording.id]);
    assert.equal(await runMediaJob(jobs, await loadMediaFixture(manifest)), true);
    const recovered = await jobs.status('alpha', recording.id);
    assert.equal(recovered.status, 'succeeded');
    assert.equal(recovered.attempt, 2);
    assert.deepEqual(recovered.result, { kind: 'transcript_candidate', sourceRevisionId: 61, fingerprint, durationMs: 1000,
        requestedRange: intent.requestedRange, segments,
        coverage: { coveredRanges: [intent.requestedRange], missingRanges: [] } });
    assert.equal((await pool.query('SELECT 1 FROM processing_job_media WHERE id = $1', [recording.id])).rowCount, 0);
});

test('concurrent submissions respect queue limits and cannot consume another workload budget', async (t) => {
    const { jobs } = await fixture(t);
    const quiz = { ...sample, workload: 'quiz' as const };
    const submissions = await Promise.allSettled(
        Array.from({ length: 10 }, (_, index) => jobs.submit('alpha', `quota-${index}`, quiz)),
    );
    const accepted = submissions.filter((submission) => submission.status === 'fulfilled');
    const rejected = submissions.filter((submission) => submission.status === 'rejected');
    assert.equal(accepted.length, 8);
    assert.equal(rejected.length, 2);
    for (const rejection of rejected) {
        assert.equal(rejection.reason.code, 'queue_limit_reached');
    }

    const keyIndex = submissions.indexOf(accepted[0]);
    const existing = await jobs.submit('alpha', `quota-${keyIndex}`, quiz);
    assert.equal(existing.created, false);
    assert.equal(existing.job.id, accepted[0].value.job.id);
    assert.equal((await jobs.submit('beta', `quota-${keyIndex}`, quiz)).created, true);
    assert.equal((await jobs.submit('alpha', 'media', { ...sample, workload: 'media' })).created, true);
    await jobs.cancel('alpha', accepted[0].value.job.id);
    assert.equal((await jobs.submit('alpha', 'capacity-resumed', quiz)).created, true);

    for (let course = 31; course <= 32; course++) {
        for (let job = 0; job < 8; job++) {
            await jobs.submit('alpha', `tenant-${course}-${job}`, { ...quiz, courseId: String(course) });
        }
    }
    await assert.rejects(jobs.submit('alpha', 'tenant-over', { ...quiz, courseId: '33' }), { code: 'queue_limit_reached' });

    for (let tenant = 0; tenant < 5; tenant++) {
        for (let job = 0; job < 8; job++) {
            const input = { ...quiz, courseId: '23' };
            const submission = jobs.submit(`tenant-${tenant}`, `global-${job}`, input);
            if (tenant === 4 && job === 7) {
                await assert.rejects(submission, { code: 'queue_limit_reached' });
            } else {
                await submission;
            }
        }
    }
    assert.equal((await jobs.submit('omega', 'assistance', { ...sample, workload: 'assistance' })).created, true);
});
