import { createHash } from 'node:crypto';
import type { Pool, PoolClient } from 'pg';
import type { Workload } from './jobs.ts';

const erasureQuota = { installation: 8192, service: 65_536 };

function erasureDigest(installation: string, key: string): string {
    return createHash('sha256').update(JSON.stringify([installation, key])).digest('hex');
}

export async function hasErasure(client: PoolClient, installation: string, key: string): Promise<boolean> {
    const result = await client.query(`
        SELECT 1 FROM processing_erasures WHERE installation = $1 AND key_digest = $2 AND expires_at > clock_timestamp()`,
    [installation, erasureDigest(installation, key)]);
    return result.rowCount !== 0;
}

export async function pruneErasureMetadata(database: Pick<Pool, 'query'>): Promise<void> {
    await database.query('DELETE FROM processing_erasures WHERE expires_at <= clock_timestamp()');
    await database.query('DELETE FROM processing_erased_admissions WHERE expires_at <= clock_timestamp()');
}

/** Called under the submission-key lock. Scope and key are installation-owned. */
export async function eraseSubmission(client: PoolClient, installation: string, key: string): Promise<boolean> {
    if (await hasErasure(client, installation, key)) {
        return true;
    }
    // Serialize the short-lived erasure guards across all installations in this database namespace.
    await client.query('SELECT pg_advisory_xact_lock(11075, hashtext(current_schema()))');
    await pruneErasureMetadata(client);
    const { rows: [total] } = await client.query<{ installation: number; service: number }>(`
        SELECT count(*) FILTER (WHERE installation = $1)::integer AS installation, count(*)::integer AS service
          FROM processing_erasures`, [installation]);
    if (total.installation >= erasureQuota.installation || total.service >= erasureQuota.service) {
        return false;
    }

    const { rows: [job] } = await client.query<{ workload: Workload }>(`
        SELECT workload FROM processing_jobs WHERE installation = $1 AND idempotency_key = $2`, [installation, key]);
    if (job) {
        // Move the admission count under the same workload lock used by quota admission.
        await client.query('SELECT pg_advisory_xact_lock(11072, hashtext($1))', [job.workload]);
        await client.query(`
            WITH erased AS (
                DELETE FROM processing_jobs WHERE installation = $1 AND idempotency_key = $2
                RETURNING installation, course_id, workload, created_at
            )
            INSERT INTO processing_erased_admissions (installation, course_id, workload, expires_at, admitted)
            SELECT installation, course_id, workload, date_trunc('minute', created_at) + interval '24 hours 1 minute', 1
              FROM erased WHERE created_at > statement_timestamp() - interval '24 hours'
            ON CONFLICT (workload, expires_at, installation, course_id) DO UPDATE
            SET admitted = processing_erased_admissions.admitted + 1`, [installation, key]);
    }
    await client.query('DELETE FROM processing_cancellations WHERE installation = $1 AND idempotency_key = $2',
        [installation, key]);
    await client.query(`
        INSERT INTO processing_erasures (installation, key_digest, expires_at)
        VALUES ($1, $2, clock_timestamp() + interval '7 days')`, [installation, erasureDigest(installation, key)]);
    return true;
}
