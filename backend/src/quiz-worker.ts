import { createHash } from 'node:crypto';
import { draftQuiz, quizFailure } from './quiz-draft.ts';
import { ProcessingError } from './jobs.ts';
import type { ProcessingJobs } from './jobs.ts';

/**
 * Runs one synthetic quiz job without calling an external provider.
 */
export async function runQuizJob(jobs: ProcessingJobs): Promise<boolean> {
    const attempt = await jobs.claim('quiz', 30_000);
    if (!attempt) {
        return false;
    }

    const { kind, sourceRevisionId, fingerprint, text } = attempt.intent;
    if ((kind !== 'quiz_probe' && kind !== 'quiz_draft') || typeof sourceRevisionId !== 'number' ||
        !Number.isSafeInteger(sourceRevisionId) || sourceRevisionId <= 0 ||
        typeof fingerprint !== 'string' || !/^[a-f0-9]{64}$/.test(fingerprint) ||
        typeof text !== 'string' || !text.trim() ||
        createHash('sha256').update(text, 'utf8').digest('hex') !== fingerprint) {
        await jobs.fail(attempt.id, attempt.token, false, 0, kind === 'quiz_draft' ? quizFailure('invalid_source') : null,
            'invalid_source');
        return true;
    }

    const candidate = kind === 'quiz_draft'
        ? draftQuiz({ sourceRevisionId, fingerprint, text }, attempt.intent)
        : { kind: 'quiz_probe' as const, sourceRevisionId, fingerprint };
    if (candidate && typeof candidate === 'object' && !Array.isArray(candidate) && candidate.kind === 'quiz_draft_error') {
        await jobs.fail(attempt.id, attempt.token, false, 0, candidate, candidate.code);
    } else {
        try {
            await jobs.complete(attempt.id, attempt.token, candidate);
        } catch (error) {
            if (!(error instanceof ProcessingError) || error.code !== 'result_too_large') {
                throw error;
            }
            await jobs.fail(attempt.id, attempt.token, false, 0, quizFailure('result_too_large'), 'result_too_large');
        }
    }
    return true;
}
