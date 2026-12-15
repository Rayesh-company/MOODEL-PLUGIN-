import { createHash, timingSafeEqual } from 'node:crypto';
import { createServer } from 'node:http';
import type { IncomingMessage, ServerResponse } from 'node:http';
import { createServer as createHttpsServer } from 'node:https';
import type { ServerOptions as HttpsServerOptions } from 'node:https';
import { ProcessingError } from './jobs.ts';
import type { JobInput, ProcessingJobs, Workload } from './jobs.ts';
import { maxMediaBytes, mediaIntent, wavDurationMs } from './media.ts';
import { indexInput, publicationInput, searchInput } from './knowledge.ts';
import { assistantInput, runAssistant } from './assistant.ts';
import type { AssistantProvider } from './assistant.ts';
import { AssistantRequests } from './assistant-requests.ts';

const maxBodyBytes = 256 * 1024;
const maxIntentDepth = 32;
const jobRoute = /^\/v1\/jobs\/([\da-f]{8}-[\da-f]{4}-[\da-f]{4}-[\da-f]{4}-[\da-f]{12})(\/cancellation)?$/i;
const operationsRoute = /^\/v1\/operations(?:\?(.*))?$/;
const installationIdFormat = /^[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}$/i;
const assistantPollRoute = /^\/v1\/assistant\/answer-requests\/([\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12})\/poll$/;
const nonrepresentableCharacters = /[\u0000\uD800-\uDFFF]/u;

/** Enforce the JSON representation accepted by the canonical digest and PostgreSQL JSONB. */
function isRepresentable(value: unknown, depth = 0): boolean {
    if (depth > maxIntentDepth) {
        return false;
    }
    if (typeof value === 'string') {
        return !nonrepresentableCharacters.test(value);
    }
    if (typeof value === 'number') {
        return Number.isFinite(value);
    }
    if (Array.isArray(value)) {
        return value.every((item) => isRepresentable(item, depth + 1));
    }
    if (value !== null && typeof value === 'object') {
        return Object.entries(value).every(([key, item]) =>
            !nonrepresentableCharacters.test(key) && isRepresentable(item, depth + 1));
    }
    return value === null || typeof value === 'boolean';
}

function parameters(body: unknown): JobInput {
    if (typeof body !== 'object' || body === null || Array.isArray(body) || Object.keys(body).length !== 3 ||
        !('courseId' in body) || typeof body.courseId !== 'string' || !/^[1-9]\d{0,18}$/.test(body.courseId) ||
        !('workload' in body) || typeof body.workload !== 'string' || !['quiz', 'media', 'assistance'].includes(body.workload) ||
        !('intent' in body) || typeof body.intent !== 'object' || body.intent === null || Array.isArray(body.intent) ||
        !isRepresentable(body.intent)) {
        throw new ProcessingError('invalid_job', 400);
    }
    return body as JobInput;
}

async function readBody(request: IncomingMessage, maxBytes: number): Promise<Buffer> {
    if (Number(request.headers['content-length'] ?? 0) > maxBytes) {
        throw new ProcessingError('request_too_large', 413);
    }
    const chunks: Buffer[] = [];
    let bytes = 0;
    for await (const chunk of request.iterator({ destroyOnReturn: false }) as AsyncIterable<Buffer>) {
        bytes += chunk.length;
        if (bytes > maxBytes) {
            throw new ProcessingError('request_too_large', 413);
        }
        chunks.push(chunk);
    }
    return Buffer.concat(chunks, bytes);
}

async function readJson(request: IncomingMessage): Promise<unknown> {
    if (request.headers['content-type']?.split(';')[0].trim().toLowerCase() !== 'application/json') {
        throw new ProcessingError('content_type_required', 415);
    }
    const body = await readBody(request, maxBodyBytes);
    try {
        const text = new TextDecoder('utf-8', { fatal: true }).decode(body);
        return JSON.parse(text);
    } catch {
        throw new ProcessingError('invalid_json', 400);
    }
}

async function readMedia(request: IncomingMessage) {
    const headers = request.headers;
    if (headers['content-type']?.toLowerCase() !== 'audio/wav' || headers['content-encoding'] !== undefined) {
        throw new ProcessingError('media_content_type_required', 415);
    }
    const courseId = headers['x-rayesh-course-id'];
    const decimal = (name: string) => {
        const value = headers[name];
        return typeof value === 'string' && /^(?:0|[1-9]\d{0,15})$/.test(value) ? Number(value) : undefined;
    };
    const intent = mediaIntent({ kind: 'transcript_request', sourceRevisionId: decimal('x-rayesh-source-revision'),
        fingerprint: headers['x-rayesh-source-sha256'], language: headers['x-rayesh-language'], requestedRange: {
            startMs: decimal('x-rayesh-range-start-ms'), endMs: decimal('x-rayesh-range-end-ms'),
        } });
    if (typeof courseId !== 'string' || !/^[1-9]\d{0,18}$/.test(courseId) || !intent) {
        throw new ProcessingError('invalid_media_job', 400);
    }
    const wav = await readBody(request, maxMediaBytes);
    const durationMs = wavDurationMs(wav);
    if (!durationMs || intent.requestedRange.endMs > durationMs || createHash('sha256').update(wav).digest('hex') !== intent.fingerprint) {
        throw new ProcessingError('invalid_media_source', 422);
    }
    return { courseId, intent, wav };
}

function send(response: ServerResponse, status: number, body: unknown): void {
    response.writeHead(status, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
    response.end(JSON.stringify(body));
}

function idempotencyKey(request: IncomingMessage): string {
    const key = request.headers['idempotency-key'];
    if (typeof key !== 'string' || !/^[\x21-\x7e]{1,128}$/.test(key)) {
        throw new ProcessingError('idempotency_key_required', 400);
    }
    return key;
}

export interface ProcessingServerOptions {
    tls?: Pick<HttpsServerOptions, 'cert' | 'key'>;
    workloads?: ReadonlySet<Workload>;
    mediaRecordings?: ReadonlyMap<string, { bytes: number; durationMs: number }>;
    assistantProvider?: AssistantProvider;
    assistantInstallation?: string;
}

export function createProcessingServer(jobs: ProcessingJobs, installations: Record<string, string>,
    options: ProcessingServerOptions = {}) {
    const entries = Object.entries(installations);
    if (entries.length === 0 || entries.some(([name, token]) => !/^[\w-]{1,128}$/.test(name) ||
        typeof token !== 'string' || !/^[\x21-\x7e]{24,256}$/.test(token)) ||
        new Set(Object.values(installations)).size !== entries.length) {
        throw new Error('Provide unique installation names and opaque authentication tokens.');
    }
    const digest = (token: string) => createHash('sha256').update(token).digest();
    const credentials = entries.map(([name, token]) => ({ name, hash: digest(token) }));
    const mediaUploads = new Map<string, number>();
    const assistantRequests = new AssistantRequests();
    let activeMediaUploads = 0;

    const handle = async (request: IncomingMessage, response: ServerResponse) => {
        try {
            const token = request.headers.authorization?.match(/^Bearer ([\x21-\x7e]{24,256})$/i)?.[1];
            const presented = token && digest(token);
            const installation = presented && credentials.find(({ hash }) => timingSafeEqual(hash, presented))?.name;
            if (!installation) {
                throw new ProcessingError('authentication_required', 401);
            }

            if (request.method === 'GET' && request.url === '/v1/identity') {
                send(response, 200, { installationId: await jobs.identity(installation) });
                return;
            }
            const route = request.url?.match(jobRoute);
            const erasure = request.method === 'POST' && request.url === '/v1/jobs/erasure';
            const media = request.method === 'POST' && request.url === '/v1/jobs/media';
            const knowledgeIndex = request.method === 'POST' && request.url === '/v1/knowledge/index';
            const knowledgeSearch = request.method === 'POST' && request.url === '/v1/knowledge/search';
            const knowledgeRevoke = request.method === 'POST' && request.url === '/v1/knowledge/revoke';
            const assistantAnswer = request.method === 'POST' && request.url === '/v1/assistant/answer';
            const assistantSubmit = request.method === 'POST' && request.url === '/v1/assistant/answer-requests';
            const assistantPollId = request.method === 'POST' ? request.url?.match(assistantPollRoute)?.[1] : undefined;
            const assistantOperation = assistantAnswer || assistantSubmit || assistantPollId;
            const keyAction = request.method === 'POST' && (request.url === '/v1/jobs' || request.url === '/v1/jobs/cancellation');
            const installationId = request.headers['x-rayesh-installation-id'];
            if (erasure || media || knowledgeIndex || knowledgeSearch || knowledgeRevoke || assistantOperation ||
                (installationId !== undefined && (route || keyAction))) {
                if (typeof installationId !== 'string' || !installationIdFormat.test(installationId)) {
                    throw new ProcessingError('installation_identity_required', 400);
                }
                if (!await jobs.matchesIdentity(installation, installationId)) {
                    throw new ProcessingError('installation_identity_mismatch', 409);
                }
            }

            if (knowledgeIndex) {
                const input = indexInput(await readJson(request));
                if (!input) {
                    throw new ProcessingError('invalid_knowledge_index', 400);
                }
                if (!await jobs.indexKnowledge(installation, input)) {
                    throw new ProcessingError('knowledge_index_conflict', 409);
                }
                const { courseId, publicationId, artifactRevisionId, sourceRevisionId, fingerprint } = input;
                send(response, 200, { courseId, publicationId, artifactRevisionId, sourceRevisionId, fingerprint, status: 'ready' });
                return;
            }
            if (knowledgeSearch) {
                const input = searchInput(await readJson(request));
                if (!input) {
                    throw new ProcessingError('invalid_knowledge_search', 400);
                }
                send(response, 200, await jobs.searchKnowledge(installation, input));
                return;
            }
            if (knowledgeRevoke) {
                const input = publicationInput(await readJson(request));
                if (!input) {
                    throw new ProcessingError('invalid_knowledge_revoke', 400);
                }
                if (!await jobs.revokeKnowledge(installation, input)) {
                    throw new ProcessingError('knowledge_index_conflict', 409);
                }
                send(response, 200, { ...input, status: 'revoked' });
                return;
            }

            if (assistantSubmit || assistantPollId) {
                const owner = request.headers['x-rayesh-assistant-owner'];
                if (typeof owner !== 'string' || !/^[\da-f]{32}$/.test(owner)) {
                    throw new ProcessingError('assistant_owner_required', 400);
                }
                if (!options.assistantProvider || (options.assistantInstallation && options.assistantInstallation !== installation)) {
                    send(response, 200, { status: 'unavailable' });
                    return;
                }
                if (assistantPollId) {
                    send(response, 200, assistantRequests.poll(installation, owner, assistantPollId));
                    return;
                }
                const input = assistantInput(await readJson(request));
                if (!input) {
                    throw new ProcessingError('invalid_assistant_request', 400);
                }
                const receipt = assistantRequests.submit(installation, owner, input, options.assistantProvider);
                send(response, receipt.status === 'pending' ? 202 : 200, receipt);
                return;
            }

            if (assistantAnswer) {
                const input = assistantInput(await readJson(request));
                if (!input) {
                    throw new ProcessingError('invalid_assistant_request', 400);
                }
                if (!options.assistantProvider || (options.assistantInstallation && options.assistantInstallation !== installation)) {
                    send(response, 200, { status: 'unavailable' });
                    return;
                }
                const controller = new AbortController();
                const abort = () => controller.abort();
                response.once('close', abort);
                try {
                    const result = await runAssistant(input, options.assistantProvider, controller.signal);
                    if (!response.destroyed) {
                        send(response, 200, result);
                    }
                } finally {
                    response.off('close', abort);
                }
                return;
            }

            if (media) {
                if (!options.workloads?.has('media') || !options.mediaRecordings) {
                    throw new ProcessingError('workload_unavailable', 422);
                }
                const key = idempotencyKey(request);
                const uploads = mediaUploads.get(installation) ?? 0;
                if (uploads >= 2 || activeMediaUploads >= 8) {
                    throw new ProcessingError('media_upload_limit_reached', 429);
                }
                mediaUploads.set(installation, uploads + 1);
                activeMediaUploads++;
                try {
                    const { courseId, intent, wav } = await readMedia(request);
                    const recording = options.mediaRecordings.get(intent.fingerprint);
                    if (!recording || recording.bytes !== wav.length || recording.durationMs !== wavDurationMs(wav)) {
                        throw new ProcessingError('media_not_in_fixture', 422);
                    }
                    const { job, created } = await jobs.submitMedia(installation, key, courseId, intent, wav);
                    send(response, created ? 201 : 200, job);
                } finally {
                    activeMediaUploads--;
                    const remaining = (mediaUploads.get(installation) ?? 1) - 1;
                    if (remaining === 0) {
                        mediaUploads.delete(installation);
                    } else {
                        mediaUploads.set(installation, remaining);
                    }
                }
                return;
            }

            const operations = request.url?.match(operationsRoute);
            if (operations && request.method === 'GET') {
                const query = operations[1]?.match(/^courseId=([1-9]\d{0,18})$/);
                if (operations[1] !== undefined && !query) {
                    throw new ProcessingError('invalid_operations_scope', 400);
                }
                send(response, 200, {
                    ...await jobs.operations(installation, query?.[1]),
                    enabledWorkloads: [...(options.workloads ?? ['quiz', 'media', 'assistance'])],
                });
                return;
            }

            if (request.method === 'POST' && request.url === '/v1/jobs') {
                const key = idempotencyKey(request);
                const input = parameters(await readJson(request));
                if (options.workloads && !options.workloads.has(input.workload)) {
                    throw new ProcessingError('workload_unavailable', 422);
                }
                if (input.workload === 'media') {
                    throw new ProcessingError('media_binary_required', 422);
                }
                const { job, created } = await jobs.submit(installation, key, input);
                send(response, created ? 201 : 200, job);
                return;
            }
            if (request.method === 'POST' && request.url === '/v1/jobs/cancellation') {
                const receipt = await jobs.cancelByKey(installation, idempotencyKey(request));
                request.resume();
                send(response, 200, receipt);
                return;
            }
            if (erasure) {
                const receipt = await jobs.eraseByKey(installation, idempotencyKey(request));
                request.resume();
                send(response, 200, receipt);
                return;
            }

            if (route && !route[2] && request.method === 'GET') {
                send(response, 200, await jobs.status(installation, route[1]));
                return;
            }
            if (route?.[2] && request.method === 'POST') {
                send(response, 200, await jobs.cancel(installation, route[1]));
                return;
            }
            throw new ProcessingError('route_not_found', 404);
        } catch (error) {
            request.resume();
            if (error instanceof ProcessingError) {
                send(response, error.status, { error: error.code });
            } else {
                send(response, 500, { error: 'processing_unavailable' });
            }
        }
    };
    const serverOptions = { requestTimeout: 10_000, headersTimeout: 10_000, connectionsCheckingInterval: 1000 };
    return options.tls
        ? createHttpsServer({ ...serverOptions, ...options.tls, minVersion: 'TLSv1.2' }, handle)
        : createServer(serverOptions, handle);
}
