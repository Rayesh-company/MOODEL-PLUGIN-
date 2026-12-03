import type { Pool, PoolClient } from 'pg';
import type { Workload } from './jobs.ts';

const defaults = { service: 2048, installation: 256, course: 64 };
const workloads = ['quiz', 'media', 'assistance'] as const;
const codes = ['invalid_source', 'invalid_configuration', 'unsupported_type', 'insufficient_evidence',
    'result_too_large', 'worker_failed', 'lease_exhausted', 'media_source_invalid', 'media_not_in_fixture'] as const;
export type FailureCode = typeof codes[number];

const emptyMetrics = { queued: 0, running: 0, expiredLeases: 0, awaitingRetry: 0, oldestQueuedSeconds: 0, admitted24h: 0,
    attempts24h: 0, inputBytes24h: 0, succeeded24h: 0, failed24h: 0, cancelled24h: 0, quotaRejections24h: 0 };
type Metrics = typeof emptyMetrics;
type MetricRow = Record<keyof Metrics, number | null> & { workload: Workload };
type FailureRow = { jobId: string; courseId: string; workload: Workload; attempt: number; code: FailureCode };

function fields(value: unknown, allowed?: string[]): Record<string, unknown> {
    if (typeof value !== 'object' || value === null || Array.isArray(value) ||
        (allowed && Object.keys(value).some((field) => !allowed.includes(field)))) {
        throw new Error('Invalid processing daily admission policy.');
    }
    return value as Record<string, unknown>;
}

function ceiling(value: unknown, fallback: number): number {
    if (value === undefined) {
        return fallback;
    }
    if (typeof value !== 'number' || !Number.isSafeInteger(value) || value < 0 || value > 100_000) {
        throw new Error('Invalid processing daily admission limit.');
    }
    return Math.min(value, fallback);
}

/** Local ceilings can restrict their parents. Values are admitted jobs per workload per 24 hours. */
export function dailyAdmissionPolicy(raw: unknown) {
    const config = raw === undefined ? {} : fields(raw, ['service', 'installations']);
    const service = ceiling(config.service, defaults.service);
    const installationOverrides = new Map<string, { limit: number; courses: Map<string, number> }>();
    for (const [name, value] of Object.entries(fields(config.installations === undefined ? {} : config.installations))) {
        if (!/^[\w-]{1,128}$/.test(name)) {
            throw new Error('Invalid installation in processing admission policy.');
        }
        const override = fields(value, ['limit', 'courses']);
        const limit = ceiling(override.limit, defaults.installation);
        const courses = new Map<string, number>();
        for (const [course, courseLimit] of Object.entries(fields(override.courses === undefined ? {} : override.courses))) {
            if (!/^[1-9]\d{0,18}$/.test(course)) {
                throw new Error('Invalid course in processing admission policy.');
            }
            courses.set(course, ceiling(courseLimit, defaults.course));
        }
        installationOverrides.set(name, { limit, courses });
    }

    return (installation: string, course?: string) => {
        const override = installationOverrides.get(installation);
        const installationLimit = Math.min(service, override?.limit ?? defaults.installation);
        return {
            service,
            installation: installationLimit,
            course: Math.min(installationLimit, (course ? override?.courses.get(course) : undefined) ?? defaults.course),
        };
    };
}

export async function recordQuotaRejection(client: PoolClient, installation: string, course: string, workload: Workload) {
    await client.query(`DELETE FROM processing_quota_hours WHERE hour < clock_timestamp() - interval '2 days'`);
    await client.query(`
        INSERT INTO processing_quota_hours (installation, course_id, workload, hour, rejected)
        VALUES ($1, $2, $3, date_bin('1 hour', clock_timestamp(), '2000-01-01 UTC'), 1)
        ON CONFLICT (installation, course_id, workload, hour) DO UPDATE
        SET rejected = processing_quota_hours.rejected + 1`, [installation, course, workload]);
}

/** Queries numeric accounting and stable failure codes, never job inputs or results. */
export async function readOperations(pool: Pool, installation: string, course: string | undefined, admissionLimit: number) {
    const scope = [installation, course ?? null];
    const [health, failures] = await Promise.all([
        pool.query<MetricRow>(`
            WITH counts AS (
                SELECT workload,
                       count(*) FILTER (WHERE status = 'queued')::integer AS queued,
                       count(*) FILTER (WHERE status = 'running')::integer AS running,
                       count(*) FILTER (WHERE status = 'running' AND lease_until <= CURRENT_TIMESTAMP)::integer AS "expiredLeases",
                       count(*) FILTER (WHERE status = 'queued' AND attempt > 0)::integer AS "awaitingRetry",
                       COALESCE(EXTRACT(epoch FROM CURRENT_TIMESTAMP - MIN(created_at) FILTER (WHERE status = 'queued')),
                                0)::integer AS "oldestQueuedSeconds",
                       count(*) FILTER (WHERE created_at > CURRENT_TIMESTAMP - interval '24 hours')::integer AS "admitted24h",
                       COALESCE(sum(attempt) FILTER (WHERE created_at > CURRENT_TIMESTAMP - interval '24 hours'),
                                0)::integer AS "attempts24h",
                       COALESCE(sum(input_bytes) FILTER (WHERE created_at > CURRENT_TIMESTAMP - interval '24 hours'),
                                0)::double precision AS "inputBytes24h",
                       count(*) FILTER (WHERE status = 'succeeded' AND state_changed_at > CURRENT_TIMESTAMP - interval '24 hours')
                           ::integer AS "succeeded24h",
                       count(*) FILTER (WHERE status = 'failed' AND state_changed_at > CURRENT_TIMESTAMP - interval '24 hours')
                           ::integer AS "failed24h",
                       count(*) FILTER (WHERE status = 'cancelled' AND state_changed_at > CURRENT_TIMESTAMP - interval '24 hours')
                           ::integer AS "cancelled24h"
                  FROM processing_jobs
                 WHERE installation = $1 AND ($2::text IS NULL OR course_id = $2)
                   AND (status IN ('queued', 'running') OR created_at > CURRENT_TIMESTAMP - interval '24 hours'
                        OR state_changed_at > CURRENT_TIMESTAMP - interval '24 hours')
                 GROUP BY workload
            ), rejections AS (
                SELECT workload, sum(rejected)::double precision AS "quotaRejections24h"
                  FROM processing_quota_hours
                 WHERE installation = $1 AND ($2::text IS NULL OR course_id = $2)
                   AND hour >= date_bin('1 hour', CURRENT_TIMESTAMP, '2000-01-01 UTC') - interval '23 hours'
                 GROUP BY workload
            ), erased AS (
                SELECT workload, sum(admitted)::integer AS admitted
                  FROM processing_erased_admissions
                 WHERE installation = $1 AND ($2::text IS NULL OR course_id = $2) AND expires_at > CURRENT_TIMESTAMP
                 GROUP BY workload
            )
            SELECT w.workload, c.queued, c.running, c."expiredLeases", c."awaitingRetry", c."oldestQueuedSeconds",
                   COALESCE(c."admitted24h", 0) + COALESCE(e.admitted, 0) AS "admitted24h", c."attempts24h", c."inputBytes24h",
                   c."succeeded24h", c."failed24h", c."cancelled24h", r."quotaRejections24h"
              FROM (VALUES ('quiz'), ('media'), ('assistance')) w(workload)
              LEFT JOIN counts c USING (workload) LEFT JOIN rejections r USING (workload) LEFT JOIN erased e USING (workload)`, scope),
        pool.query<FailureRow>(`
            SELECT id AS "jobId", course_id AS "courseId", workload, attempt, failure_code AS code
              FROM processing_jobs
             WHERE installation = $1 AND ($2::text IS NULL OR course_id = $2)
               AND status = 'failed' AND state_changed_at > CURRENT_TIMESTAMP - interval '24 hours'
               AND failure_code = ANY($3::text[])
             ORDER BY state_changed_at DESC, id LIMIT 20`, [...scope, codes]),
    ]);
    const metrics = workloads.map((workload) => {
        const row = health.rows.find((entry) => entry.workload === workload);
        const values = { ...emptyMetrics };
        for (const field of Object.keys(values) as (keyof Metrics)[]) {
            values[field] = row?.[field] ?? 0;
        }
        return { workload, admissionLimit24h: admissionLimit, ...values };
    });
    return { workloads: metrics, failures: failures.rows };
}
