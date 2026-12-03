export const maxMediaBytes = 2 * 1024 * 1024;
export const maxMediaMilliseconds = 60_000;
export const pcmBytesPerMillisecond = 32;

export type Language = 'fa' | 'en';
export type Range = { startMs: number; endMs: number };
export type MediaIntent = {
    kind: 'transcript_request';
    sourceRevisionId: number;
    fingerprint: string;
    language: Language;
    requestedRange: Range;
};

export function isRecord(value: unknown): value is Record<string, unknown> {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}

export function isLanguage(value: unknown): value is Language {
    return value === 'fa' || value === 'en';
}

export function isFingerprint(value: unknown): value is string {
    return typeof value === 'string' && /^[a-f0-9]{64}$/.test(value);
}

export function isRange(value: unknown, durationMs = maxMediaMilliseconds): value is Range {
    if (!isRecord(value)) {
        return false;
    }
    const { startMs, endMs } = value;
    return typeof startMs === 'number' && typeof endMs === 'number' && Number.isInteger(startMs) && Number.isInteger(endMs) &&
        startMs >= 0 && endMs > startMs && endMs <= durationMs;
}

export function mediaIntent(body: unknown): MediaIntent | undefined {
    if (!isRecord(body)) {
        return;
    }
    const { kind, sourceRevisionId, fingerprint, language, requestedRange } = body;
    if (kind === 'transcript_request' && typeof sourceRevisionId === 'number' && Number.isSafeInteger(sourceRevisionId) &&
        sourceRevisionId > 0 && isFingerprint(fingerprint) && isLanguage(language) && isRange(requestedRange)) {
        return { kind, sourceRevisionId, fingerprint, language, requestedRange: {
            startMs: requestedRange.startMs, endMs: requestedRange.endMs,
        } };
    }
}

/** Reads only the canonical RIFF header. Ancillary chunks may contain private metadata. */
export function wavDurationMs(wav: Buffer): number | undefined {
    if (wav.length <= 44 || wav.length > maxMediaBytes || wav.toString('latin1', 0, 4) !== 'RIFF' ||
        wav.readUInt32LE(4) !== wav.length - 8 || wav.toString('latin1', 8, 16) !== 'WAVEfmt ' ||
        wav.readUInt32LE(16) !== 16 || wav.readUInt16LE(20) !== 1 || wav.readUInt16LE(22) !== 1 ||
        wav.readUInt32LE(24) !== 16_000 || wav.readUInt32LE(28) !== 32_000 || wav.readUInt16LE(32) !== 2 ||
        wav.readUInt16LE(34) !== 16 || wav.toString('latin1', 36, 40) !== 'data') {
        return;
    }
    const bytes = wav.readUInt32LE(40);
    if (bytes !== wav.length - 44 || bytes % 2 !== 0 || bytes > maxMediaMilliseconds * pcmBytesPerMillisecond) {
        return;
    }
    return Math.ceil(bytes / pcmBytesPerMillisecond);
}
