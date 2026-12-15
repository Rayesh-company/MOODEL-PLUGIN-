import { addAbortListener } from 'node:events';

const maxQuestionBytes = 512;
const maxEvidenceBytes = 32 * 1024;
const maxEvidenceSegments = 128;
export const maxAssistantDeadlineMs = 120_000;
const maxBlockBytes = 2048;
const evidenceIdFormat = /^E[1-9]\d{0,2}$/;
const invalidText = /[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F\uD800-\uDFFF]/u;

interface Evidence {
    id: string;
    text: string;
}

export interface AssistantRequest {
    requestId: string;
    question: string;
    language: 'fa';
    policy: 'explain';
    evidence: Evidence[];
    /** Absolute Unix time in milliseconds, shared by both model operations. */
    deadlineMs: number;
}

interface AnswerBlock {
    text: string;
    evidenceIds: string[];
}

export interface AssistantCandidate {
    schemaVersion: 1;
    language: 'fa';
    decision: 'answer' | 'clarify' | 'abstain';
    directAnswer: AnswerBlock | null;
    explanation: AnswerBlock[];
    example: AnswerBlock | null;
    clarifyingQuestion: AnswerBlock | null;
    limitations: AnswerBlock[];
}

export interface VerificationBlock {
    blockId: string;
    text: string;
    excerpts: Evidence[];
}

export interface AssistantProvider {
    generate(request: AssistantRequest, signal: AbortSignal): Promise<unknown>;
    verify(blocks: VerificationBlock[], signal: AbortSignal, requestId: string): Promise<unknown>;
}

export type AssistantResult = { status: 'candidate'; candidate: AssistantCandidate } | { status: 'unavailable' };

function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function hasKeys(value: Record<string, unknown>, keys: readonly string[]): boolean {
    return Object.keys(value).length === keys.length && keys.every((key) => Object.hasOwn(value, key));
}

function isText(value: unknown, limit: number): value is string {
    return typeof value === 'string' && value.trim().length > 0 && !invalidText.test(value) &&
        Buffer.byteLength(value) <= limit;
}

function isEvidence(value: unknown): value is Evidence {
    return isRecord(value) && hasKeys(value, ['id', 'text']) &&
        typeof value.id === 'string' && evidenceIdFormat.test(value.id) && isText(value.text, maxEvidenceBytes);
}

/** Validate the wire contract independently of model output or Moodle metadata. */
export function assistantInput(value: unknown): AssistantRequest | null {
    if (!isRecord(value) || !hasKeys(value, ['requestId', 'question', 'language', 'policy', 'evidence', 'deadlineMs'])) {
        return null;
    }
    const { requestId, question, language, policy, evidence, deadlineMs } = value;
    if (typeof requestId !== 'string' || !/^[\w-]{1,128}$/.test(requestId) ||
        !isText(question, maxQuestionBytes) || language !== 'fa' || policy !== 'explain' ||
        typeof deadlineMs !== 'number' || !Number.isSafeInteger(deadlineMs) || deadlineMs < 1 ||
        !Array.isArray(evidence) || evidence.length === 0 || evidence.length > maxEvidenceSegments ||
        !evidence.every(isEvidence) || new Set(evidence.map(({ id }) => id)).size !== evidence.length ||
        evidence.reduce((bytes, { text }) => bytes + Buffer.byteLength(text), 0) > maxEvidenceBytes) {
        return null;
    }
    return { requestId, question, language, policy, evidence, deadlineMs };
}

function candidateOutput(value: unknown, availableIds: ReadonlySet<string>): AssistantCandidate | null {
    if (!isRecord(value) || !hasKeys(value, ['schemaVersion', 'language', 'decision', 'directAnswer',
        'explanation', 'example', 'clarifyingQuestion', 'limitations'])) {
        return null;
    }
    function isBlock(block: unknown): block is AnswerBlock {
        return isRecord(block) && hasKeys(block, ['text', 'evidenceIds']) && isText(block.text, maxBlockBytes) &&
            Array.isArray(block.evidenceIds) && block.evidenceIds.length <= maxEvidenceSegments &&
            block.evidenceIds.every((id: unknown) => typeof id === 'string' && availableIds.has(id)) &&
            new Set(block.evidenceIds).size === block.evidenceIds.length;
    }
    function isBlockList(blocks: unknown): blocks is AnswerBlock[] {
        return Array.isArray(blocks) && blocks.length <= 8 && blocks.every(isBlock);
    }
    const { schemaVersion, language, decision, directAnswer, explanation, example, clarifyingQuestion, limitations } = value;
    if (schemaVersion !== 1 || language !== 'fa' ||
        (decision !== 'answer' && decision !== 'clarify' && decision !== 'abstain') ||
        (directAnswer !== null && !isBlock(directAnswer)) || !isBlockList(explanation) ||
        (example !== null && !isBlock(example)) || (clarifyingQuestion !== null && !isBlock(clarifyingQuestion)) ||
        !isBlockList(limitations)) {
        return null;
    }
    if (decision === 'answer') {
        if (!directAnswer?.evidenceIds.length || !explanation.length || explanation.some(({ evidenceIds }) => !evidenceIds.length) ||
            (example !== null && !example.evidenceIds.length) || clarifyingQuestion !== null) {
            return null;
        }
    } else if (directAnswer !== null || explanation.length || example !== null ||
        (decision === 'clarify' && clarifyingQuestion === null) ||
        (decision === 'abstain' && (clarifyingQuestion !== null || !limitations.length))) {
        return null;
    }
    return { schemaVersion, language, decision, directAnswer, explanation, example, clarifyingQuestion, limitations };
}

function verificationBlocks(candidate: AssistantCandidate, evidence: ReadonlyMap<string, Evidence>): VerificationBlock[] {
    const blocks: VerificationBlock[] = [];
    function add(blockId: string, block: AnswerBlock | null): void {
        if (block) {
            blocks.push({ blockId, text: block.text, excerpts: block.evidenceIds.map((id) => evidence.get(id)!) });
        }
    }
    add('directAnswer', candidate.directAnswer);
    candidate.explanation.forEach((block, index) => add(`explanation:${index}`, block));
    add('example', candidate.example);
    add('clarifyingQuestion', candidate.clarifyingQuestion);
    candidate.limitations.forEach((block, index) => add(`limitations:${index}`, block));
    return blocks;
}

function allSupported(verdicts: unknown, blockIds: Set<string>): boolean {
    return Array.isArray(verdicts) && verdicts.length === blockIds.size && verdicts.every((item: unknown) =>
        isRecord(item) && hasKeys(item, ['blockId', 'verdict']) && item.verdict === 'supported' &&
        typeof item.blockId === 'string' && blockIds.delete(item.blockId));
}

/** Stop waiting at the deadline even if a provider has not responded to cancellation. */
async function beforeAbort<T>(signal: AbortSignal, operation: () => Promise<T>): Promise<T> {
    signal.throwIfAborted();
    let subscription: ReturnType<typeof addAbortListener> | undefined;
    try {
        return await Promise.race([
            new Promise<never>((_, reject) => {
                subscription = addAbortListener(signal, () => reject(signal.reason));
            }),
            operation(),
        ]);
    } finally {
        subscription?.[Symbol.dispose]();
    }
}

export async function runAssistant(request: AssistantRequest, provider: AssistantProvider, signal: AbortSignal): Promise<AssistantResult> {
    const unavailable = { status: 'unavailable' } as const;
    const input = assistantInput(request);
    const remaining = input ? input.deadlineMs - Date.now() : 0;
    if (!input || remaining <= 0 || remaining > maxAssistantDeadlineMs || signal.aborted) {
        return unavailable;
    }
    const deadline = AbortSignal.any([signal, AbortSignal.timeout(remaining)]);
    try {
        const evidence = new Map(input.evidence.map(({ id, text }) => [id, { id, text }]));
        const generated = await beforeAbort(deadline, () => provider.generate(input, deadline));
        const candidate = candidateOutput(generated, new Set(evidence.keys()));
        if (!candidate || Date.now() >= input.deadlineMs) {
            return unavailable;
        }
        const blocks = verificationBlocks(candidate, evidence);
        const blockIds = new Set(blocks.map(({ blockId }) => blockId));
        const verdicts = await beforeAbort(deadline, () => provider.verify(blocks, deadline, input.requestId));
        return !deadline.aborted && Date.now() < input.deadlineMs && allSupported(verdicts, blockIds) ?
            { status: 'candidate', candidate } : unavailable;
    } catch {
        return unavailable;
    }
}
