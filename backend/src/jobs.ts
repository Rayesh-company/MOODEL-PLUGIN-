import { createHash, randomUUID } from 'node:crypto';
import { readFile } from 'node:fs/promises';
import type { Pool, PoolClient } from 'pg';
import { eraseSubmission, hasErasure, pruneErasureMetadata } from './erasure.ts';
import { dailyAdmissionPolicy, readOperations, recordQuotaRejection } from './operations.ts';
import type { FailureCode } from './operations.ts';
import type { MediaIntent } from './media.ts';
import { readKnowledge, revokeKnowledge, writeKnowledge } from './knowledge.ts';

export type Workload = 'quiz' | 'media' | 'assistance';
type Status = 'queued' | 'running' | 'succeeded' | 'failed' | 'cancelled';
export type Json = null | boolean | number | string | Json[] | { [key: string]: Json };

export interface JobInput {
    workload: Workload;
    courseId: string;
    intent: { [key: string]: Json };
}

interface JobRow {
    id: string;
    course_id: string;
    workload: Workload;
    status: Status;
    attempt: number;
    result: Json;
    intent_digest: string;
}

export interface Attempt {
    id: string;
    installation: string;
    courseId: string;
    workload: Workload;
    intent: JobInput['intent'];
    attempt: number;
    token: string;
}

interface ClaimedRow extends JobRow {
    installation: string;
    intent: JobInput['intent'];
    attempt_token: string;
}

const ownedAttempt = "id = $1 AND attempt_token = $2 AND status = 'running' AND lease_until > clock_timestamp()";
const activeQuota = { course: 8, installation: 24, workload: 64 };
const mediaActiveQuota = { course: 2, installation: 6, workload: 12 };
const cancellationQuota = { installation: 256, global: 4096 };

function publicJob(row: JobRow) {
    return {
        id: row.id,
        courseId: row.course_id,
        workload: row.workload,
        status: row.status,
        attempt: row.attempt,
        result: row.result,
    };
}

function canonical(value: Json): string {
    if (Array.isArray(value)) {
        return `[${value.map(canonical).join(',')}]`;
    }
    if (value !== null && typeof value === 'object') {
        return `{${Object.keys(value).sort().map((key) => JSON.stringify(key) + ':' + canonical(value[key])).join(',')}}`;
    }
    return JSON.stringify(value);
}

export class ProcessingError extends Error {
    code: string;
    status: number;

    constructor(code: string, status: number) {
        super(code);
        this.code = code;
        this.status = status;
    }
}

async function transaction<T>(pool: Pool, action: (client: PoolClient) => Promise<T>): Promise<T> {
    const client = await pool.connect();
    try {
        await client.query('BEGIN');
        const result = await action(client);
        await client.query('COMMIT');
        return result;
    } catch (error) {
        await client.query('ROLLBACK');
        throw error;
    } finally {
        client.release();
    }
}

async function lockSubmissionKey(client: PoolClient, installation: string, key: string): Promise<void> {
    await client.query('SELECT pg_advisory_xact_lock(11071, hashtext($1))', [JSON.stringify([installation, key])]);
}

export async function initialize(pool: Pool): Promise<void> {
    const schema = await readFile(new URL('./schema.sql', import.meta.url), 'utf8');
    await transaction(pool, async (client) => {
        await client.query('SELECT pg_advisory_xact_lock(11073, hashtext(current_schema()))');
        await client.query(schema);
    });
}

export class ProcessingJobs {
    private pool: Pool;
    private dailyLimit: ReturnType<typeof dailyAdmissionPolicy>;

    async indexKnowledge(installation: string, input: Parameters<typeof writeKnowledge>[2]) {
        return transaction(this.pool, (client) => writeKnowledge(client, installation, input));
    }

    async searchKnowledge(installation: string, input: Parameters<typeof readKnowledge>[2]) {
        return readKnowledge(this.pool, installation, input);
    }

    async revokeKnowledge(installation: string, input: Parameters<typeof revokeKnowledge>[2]) {
        return transaction(this.pool, (client) => revokeKnowledge(client, installation, input));
    }

    constructor(pool: Pool, policy?: unknown) {
        this.pool = pool;
        this.dailyLimit = dailyAdmissionPolicy(policy);
    }

    async identity(installation: string): Promise<string> {
        const existing = await this.pool.query<{ identity: string }>(`
            SELECT identity FROM processing_installation_identities WHERE installation = $1`, [installation]);
        if (existing.rows[0]) {
            return existing.rows[0].identity;
        }
        const created = await this.pool.query<{ identity: string }>(`
            INSERT INTO processing_installation_identities (installation, identity) VALUES ($1, $2)
            ON CONFLICT (installation) DO UPDATE SET installation = EXCLUDED.installation
            RETURNING identity`, [installation, randomUUID()]);
        return created.rows[0].identity;
    }

    async matchesIdentity(installation: string, expected: string): Promise<boolean> {
        const result = await this.pool.query(`
            SELECT 1 FROM processing_installation_identities WHERE installation = $1 AND identity = $2`,
        [installation, expected]);
        return result.rowCount === 1;
    }

    async submit(installation: string, key: string, input: JobInput) {
        return this.admit(installation, key, input);
    }

    async submitMedia(installation: string, key: string, courseId: string, intent: MediaIntent, wav: Buffer) {
        return this.admit(installation, key, { courseId, workload: 'media', intent }, wav);
    }

    private async admit(installation: string, key: string, input: JobInput, wav?: Buffer) {
        const encoded = canonical({ ...input });
        const digest = createHash('sha256').update(encoded).digest('hex');
        const result = await transaction(this.pool, async (client) => {
            await lockSubmissionKey(client, installation, key);
            if (await hasErasure(client, installation, key)) {
                throw new ProcessingError('idempotency_erased', 409);
            }
            const existing = (await client.query<JobRow>(
                'SELECT * FROM processing_jobs WHERE installation = $1 AND idempotency_key = $2', [installation, key],
            )).rows[0];
            if (existing) {
                if (existing.intent_digest !== digest) {
                    throw new ProcessingError('idempotency_conflict', 409);
                }
                return { job: publicJob(existing), created: false };
            }
            if (await this.hasCancellation(client, installation, key)) {
                throw new ProcessingError('idempotency_cancelled', 409);
            }

            // The workload lock serializes admission for all scopes that share capacity.
            await client.query('SELECT pg_advisory_xact_lock(11072, hashtext($1))', [input.workload]);
            const { rows: [usage] } = await client.query<{
                course: number; installation: number; workload: number; course_day: number; installation_day: number; workload_day: number;
            }>(`
                SELECT count(*) FILTER (WHERE active AND installation = $2 AND course_id = $3)::integer AS course,
                       count(*) FILTER (WHERE active AND installation = $2)::integer AS installation,
                       count(*) FILTER (WHERE active)::integer AS workload,
                       COALESCE(sum(admitted) FILTER (WHERE installation = $2 AND course_id = $3), 0)::integer AS course_day,
                       COALESCE(sum(admitted) FILTER (WHERE installation = $2), 0)::integer AS installation_day,
                       COALESCE(sum(admitted), 0)::integer AS workload_day
                  FROM (
                      SELECT installation, course_id, status IN ('queued', 'running') AS active,
                             (created_at > statement_timestamp() - interval '24 hours')::integer AS admitted
                        FROM processing_jobs WHERE workload = $1 AND (status IN ('queued', 'running')
                          OR created_at > statement_timestamp() - interval '24 hours')
                      UNION ALL
                      SELECT installation, course_id, false, admitted FROM processing_erased_admissions
                       WHERE workload = $1 AND expires_at > statement_timestamp()
                  ) AS recent_or_active`,
            [input.workload, installation, input.courseId]);
            const limit = this.dailyLimit(installation, input.courseId);
            const activeLimit = input.workload === 'media' ? mediaActiveQuota : activeQuota;
            const queueFull = usage.course >= activeLimit.course || usage.installation >= activeLimit.installation ||
                usage.workload >= activeLimit.workload;
            const dailyLimitReached = usage.course_day >= limit.course || usage.installation_day >= limit.installation ||
                usage.workload_day >= limit.service;
            if (queueFull || dailyLimitReached) {
                await recordQuotaRejection(client, installation, input.courseId, input.workload);
                return new ProcessingError(queueFull ? 'queue_limit_reached' : 'daily_limit_reached', 429);
            }

            const { rows: [created] } = await client.query<JobRow>(`
                INSERT INTO processing_jobs (id, installation, idempotency_key, workload, course_id,
                                             intent, intent_digest, status, max_attempts, input_bytes, state_changed_at)
                VALUES ($1, $2, $3, $4, $5, $6, $7, 'queued', 3, $8, clock_timestamp())
                RETURNING *`,
            [randomUUID(), installation, key, input.workload, input.courseId, input.intent, digest,
                Buffer.byteLength(encoded) + (wav?.length ?? 0)]);
            if (wav) {
                await client.query('INSERT INTO processing_job_media (id, wav) VALUES ($1, $2)', [created.id, wav]);
            }
            return { job: publicJob(created), created: true };
        });
        if (result instanceof ProcessingError) {
            throw result;
        }
        return result;
    }

    async operations(installation: string, course?: string) {
        const limits = this.dailyLimit(installation, course);
        return readOperations(this.pool, installation, course, course ? limits.course : limits.installation);
    }

    async status(installation: string, id: string) {
        const result = await this.pool.query<JobRow>(
            'SELECT * FROM processing_jobs WHERE installation = $1 AND id = $2', [installation, id],
        );
        if (!result.rows[0]) {
            throw new ProcessingError('job_not_found', 404);
        }
        return publicJob(result.rows[0]);
    }

    async cancel(installation: string, id: string) {
        return this.cancelStoredJob(this.pool, installation, id);
    }

    /**
     * Cancels a job, or reserves the submission key if the request has yet to reach the worker.
     */
    async cancelByKey(installation: string, key: string) {
        return transaction(this.pool, async (client) => {
            await lockSubmissionKey(client, installation, key);
            if (await hasErasure(client, installation, key)) {
                return { status: 'cancelled' };
            }
            const existing = (await client.query<{ id: string }>(
                'SELECT id FROM processing_jobs WHERE installation = $1 AND idempotency_key = $2', [installation, key],
            )).rows[0];
            if (existing) {
                return this.cancelStoredJob(client, installation, existing.id);
            }
            if (await this.hasCancellation(client, installation, key)) {
                return { status: 'cancelled' };
            }

            // Serialize admission for cancellation records without evicting any active key.
            await client.query('SELECT pg_advisory_xact_lock(11074, hashtext(current_schema()))');
            await client.query('DELETE FROM processing_cancellations WHERE expires_at <= clock_timestamp()');
            const { rows: [total] } = await client.query<{ installation: number; global: number }>(`
                SELECT count(*) FILTER (WHERE installation = $1)::integer AS installation,
                       count(*)::integer AS global
                  FROM processing_cancellations`, [installation]);
            if (total.installation >= cancellationQuota.installation || total.global >= cancellationQuota.global) {
                throw new ProcessingError('cancellation_limit_reached', 429);
            }
            await client.query(`
                INSERT INTO processing_cancellations (installation, idempotency_key, expires_at)
                VALUES ($1, $2, clock_timestamp() + interval '7 days')`, [installation, key]);
            return { status: 'cancelled' };
        });
    }

    async eraseByKey(installation: string, key: string) {
        return transaction(this.pool, async (client) => {
            await lockSubmissionKey(client, installation, key);
            if (!await eraseSubmission(client, installation, key)) {
                throw new ProcessingError('erasure_limit_reached', 429);
            }
            return { status: 'erased' };
        });
    }

    async pruneErasureMetadata(): Promise<void> {
        await pruneErasureMetadata(this.pool);
    }

    private async hasCancellation(client: PoolClient, installation: string, key: string): Promise<boolean> {
        const result = await client.query(`
            SELECT 1 FROM processing_cancellations
             WHERE installation = $1 AND idempotency_key = $2 AND expires_at > clock_timestamp()`, [installation, key]);
        return result.rowCount === 1;
    }

    private async cancelStoredJob(database: Pick<Pool, 'query'>, installation: string, id: string) {
        const result = await database.query<JobRow>(`
            UPDATE processing_jobs SET status = 'cancelled', lease_until = NULL, attempt_token = NULL, intent = '{}'::jsonb,
                   state_changed_at = CASE WHEN status = 'cancelled' THEN state_changed_at ELSE clock_timestamp() END
             WHERE installation = $1 AND id = $2 AND status IN ('queued', 'running', 'cancelled')
             RETURNING *`, [installation, id]);
        if (result.rows[0]) {
            return publicJob(result.rows[0]);
        }
        const existing = await database.query(
            'SELECT 1 FROM processing_jobs WHERE installation = $1 AND id = $2', [installation, id],
        );
        if (existing.rowCount === 0) {
            throw new ProcessingError('job_not_found', 404);
        }
        throw new ProcessingError('job_not_cancellable', 409);
    }

    async claim(workload: Workload, leaseMs: number): Promise<Attempt | null> {
        const token = randomUUID();
        const result = await this.pool.query<ClaimedRow>(`
            WITH exhausted AS (
                SELECT id FROM processing_jobs
                 WHERE workload = $1 AND status = 'running' AND attempt >= max_attempts
                   AND lease_until <= clock_timestamp()
                   FOR UPDATE SKIP LOCKED
            ), terminal AS (
                UPDATE processing_jobs SET status = 'failed', lease_until = NULL, attempt_token = NULL, intent = '{}'::jsonb,
                       failure_code = 'lease_exhausted', state_changed_at = clock_timestamp()
                 WHERE id IN (SELECT id FROM exhausted)
            ), candidate AS (
                SELECT id FROM processing_jobs
                 WHERE workload = $1 AND attempt < max_attempts
                   AND ((status = 'queued' AND available_at <= clock_timestamp())
                        OR (status = 'running' AND lease_until <= clock_timestamp()))
                 ORDER BY CASE status WHEN 'running' THEN lease_until ELSE available_at END, created_at, id
                 LIMIT 1
                 FOR UPDATE SKIP LOCKED
            )
            UPDATE processing_jobs
               SET status = 'running', attempt = attempt + 1, attempt_token = $2,
                   lease_until = clock_timestamp() + $3::integer * interval '1 millisecond', state_changed_at = clock_timestamp()
             WHERE id IN (SELECT id FROM candidate)
             RETURNING *`, [workload, token, leaseMs]);
        const row = result.rows[0];
        if (!row) {
            return null;
        }
        return {
            id: row.id,
            installation: row.installation,
            courseId: row.course_id,
            workload: row.workload,
            intent: row.intent,
            attempt: row.attempt,
            token: row.attempt_token,
        };
    }

    async renew(id: string, token: string, leaseMs: number): Promise<boolean> {
        const result = await this.pool.query(`
            UPDATE processing_jobs SET lease_until = clock_timestamp() + $3::integer * interval '1 millisecond'
             WHERE ${ownedAttempt}`, [id, token, leaseMs]);
        return result.rowCount === 1;
    }

    async loadMedia(id: string, token: string): Promise<Buffer | undefined> {
        const result = await this.pool.query<{ wav: Buffer }>(`
            SELECT wav FROM processing_job_media JOIN processing_jobs USING (id)
             WHERE ${ownedAttempt} AND workload = 'media'`, [id, token]);
        return result.rows[0]?.wav;
    }

    async complete(id: string, token: string, value: Json): Promise<boolean> {
        const encoded = JSON.stringify(value);
        if (Buffer.byteLength(encoded) > 256 * 1024) {
            throw new ProcessingError('result_too_large', 413);
        }
        const result = await this.pool.query(`
            UPDATE processing_jobs
               SET status = 'succeeded', result = $3::jsonb, attempt_token = NULL, lease_until = NULL, intent = '{}'::jsonb,
                   failure_code = NULL, state_changed_at = clock_timestamp()
             WHERE ${ownedAttempt}`, [id, token, encoded]);
        return result.rowCount === 1;
    }

    async fail(id: string, token: string, retryable: boolean, delayMs: number, failure: Json = null,
        code: FailureCode = 'worker_failed'): Promise<boolean> {
        const result = await this.pool.query(`
            UPDATE processing_jobs
               SET status = CASE WHEN $3::boolean AND attempt < max_attempts THEN 'queued' ELSE 'failed' END,
                   intent = CASE WHEN $3::boolean AND attempt < max_attempts THEN intent ELSE '{}'::jsonb END,
                   result = CASE WHEN $3::boolean AND attempt < max_attempts THEN NULL ELSE $5::jsonb END,
                   available_at = clock_timestamp() + $4::integer * interval '1 millisecond',
                   attempt_token = NULL, lease_until = NULL, failure_code = $6, state_changed_at = clock_timestamp()
             WHERE ${ownedAttempt}`, [id, token, retryable, delayMs, JSON.stringify(failure), code]);
        return result.rowCount === 1;
    }
}
