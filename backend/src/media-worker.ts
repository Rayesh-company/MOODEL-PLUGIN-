import { createHash } from 'node:crypto';
import { readFile } from 'node:fs/promises';
import { ProcessingError } from './jobs.ts';
import type { ProcessingJobs } from './jobs.ts';
import { isFingerprint, isLanguage, isRange, isRecord, maxMediaBytes, maxMediaMilliseconds, mediaIntent, wavDurationMs } from './media.ts';
import type { Language, Range } from './media.ts';

type Segment = Range & { text: string; language: Language };
type Recording = { bytes: number; durationMs: number; segments: Segment[] };

/** Load the trusted local fixture once. No media or text is sent to a provider. */
export async function loadMediaFixture(path: string): Promise<ReadonlyMap<string, Recording>> {
    const raw = await readFile(path, 'utf8');
    if (Buffer.byteLength(raw, 'utf8') > 256 * 1024) {
        throw new Error('The transcript fixture exceeds its manifest limit.');
    }
    const manifest: unknown = JSON.parse(raw);
    if (!isRecord(manifest) || manifest.schemaVersion !== 1 || !Array.isArray(manifest.recordings) || !manifest.recordings.length) {
        throw new Error('The transcript fixture has no supported recordings.');
    }

    const recordings = new Map<string, Recording>();
    for (const item of manifest.recordings as unknown[]) {
        if (!isRecord(item) || !isFingerprint(item.sha256) || recordings.has(item.sha256) ||
            typeof item.bytes !== 'number' || !Number.isInteger(item.bytes) || item.bytes <= 44 || item.bytes > maxMediaBytes ||
            typeof item.durationMs !== 'number' || !Number.isInteger(item.durationMs) ||
            item.durationMs <= 0 || item.durationMs > maxMediaMilliseconds || !Array.isArray(item.segments) ||
            !item.segments.length || item.segments.length > 256) {
            throw new Error('The transcript fixture has an invalid recording descriptor.');
        }
        const segments: Segment[] = [];
        let previousEnd = 0;
        let textBytes = 0;
        for (const segment of item.segments as unknown[]) {
            if (!isRecord(segment)) {
                throw new Error('The transcript fixture has an invalid or overlapping segment.');
            }
            const { language, text, startMs, endMs } = segment;
            const timing = { startMs, endMs };
            if (!isRange(timing, item.durationMs) || !isLanguage(language) || typeof text !== 'string' || !text.trim() ||
                /[\u0000\uD800-\uDFFF]/u.test(text) || Buffer.byteLength(text, 'utf8') > 4000 || timing.startMs < previousEnd) {
                throw new Error('The transcript fixture has an invalid or overlapping segment.');
            }
            textBytes += Buffer.byteLength(text, 'utf8');
            if (textBytes > 48_000) {
                throw new Error('The transcript fixture exceeds its text limit.');
            }
            segments.push({ startMs: timing.startMs, endMs: timing.endMs, text, language });
            previousEnd = timing.endMs;
        }
        recordings.set(item.sha256, { bytes: item.bytes, durationMs: item.durationMs, segments });
    }
    return recordings;
}

function coverageFor(segments: Segment[], range: Range) {
    const coveredRanges: Range[] = [];
    const missingRanges: Range[] = [];
    let cursor = range.startMs;
    for (const segment of segments) {
        if (segment.startMs > cursor) {
            missingRanges.push({ startMs: cursor, endMs: segment.startMs });
        }
        const last = coveredRanges.at(-1);
        if (last?.endMs === segment.startMs) {
            last.endMs = segment.endMs;
        } else {
            coveredRanges.push({ startMs: segment.startMs, endMs: segment.endMs });
        }
        cursor = segment.endMs;
    }
    if (cursor < range.endMs) {
        missingRanges.push({ startMs: cursor, endMs: range.endMs });
    }
    return { coveredRanges, missingRanges };
}

export async function runMediaJob(jobs: ProcessingJobs, recordings: ReadonlyMap<string, Recording>): Promise<boolean> {
    const attempt = await jobs.claim('media', 30_000);
    if (!attempt) {
        return false;
    }
    const intent = mediaIntent(attempt.intent);
    const wav = await jobs.loadMedia(attempt.id, attempt.token);
    const durationMs = wav && wavDurationMs(wav);
    if (!intent || !wav || !durationMs || !isRange(intent.requestedRange, durationMs) ||
        createHash('sha256').update(wav).digest('hex') !== intent.fingerprint) {
        await jobs.fail(attempt.id, attempt.token, false, 0,
            { kind: 'transcript_candidate_error', code: 'media_source_invalid' }, 'media_source_invalid');
        return true;
    }
    const recording = recordings.get(intent.fingerprint);
    if (!recording || recording.durationMs !== durationMs || recording.bytes !== wav.length) {
        await jobs.fail(attempt.id, attempt.token, false, 0,
            { kind: 'transcript_candidate_error', code: 'media_not_in_fixture' }, 'media_not_in_fixture');
        return true;
    }

    const { sourceRevisionId, fingerprint, requestedRange } = intent;
    // Keep only whole source segments. Timing alone cannot safely split their text.
    const segments = recording.segments.filter(({ startMs, endMs }) => startMs >= requestedRange.startMs && endMs <= requestedRange.endMs);
    try {
        await jobs.complete(attempt.id, attempt.token, {
            kind: 'transcript_candidate', sourceRevisionId, fingerprint, durationMs, requestedRange,
            coverage: coverageFor(segments, requestedRange), segments,
        });
    } catch (error) {
        if (!(error instanceof ProcessingError) || error.code !== 'result_too_large') {
            throw error;
        }
        await jobs.fail(attempt.id, attempt.token, false, 0,
            { kind: 'transcript_candidate_error', code: 'result_too_large' }, 'result_too_large');
    }
    return true;
}
