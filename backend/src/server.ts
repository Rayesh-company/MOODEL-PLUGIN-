import { once } from 'node:events';
import { readFile } from 'node:fs/promises';
import pg from 'pg';
import { createProcessingServer } from './api.ts';
import { initialize, ProcessingJobs } from './jobs.ts';
import type { Workload } from './jobs.ts';
import { loadMediaFixture } from './media-worker.ts';
import { assistantPilotFromEnv } from './assistant-provider.ts';

async function main(): Promise<void> {
    const database = process.env.RAYESH_DATABASE_URL;
    const credentials = process.env.RAYESH_INSTALLATIONS_JSON;
    const host = process.env.RAYESH_API_HOST ?? '127.0.0.1';
    const port = Number(process.env.RAYESH_API_PORT ?? '8081');
    const certFile = process.env.RAYESH_TLS_CERT_FILE;
    const keyFile = process.env.RAYESH_TLS_KEY_FILE;
    if (!database || !credentials || !Number.isInteger(port) || port < 1 || port > 65_535 ||
        Boolean(certFile) !== Boolean(keyFile) || (!certFile && !['127.0.0.1', '::1'].includes(host))) {
        throw new Error('Invalid processing API configuration');
    }

    const installations: unknown = JSON.parse(credentials);
    if (typeof installations !== 'object' || installations === null || Array.isArray(installations)) {
        throw new Error('Invalid installation credentials');
    }
    const assistant = assistantPilotFromEnv(process.env, {
        observe: (event) => console.info(JSON.stringify({ kind: 'assistant_provider_call', ...event })),
    });
    if (assistant && !Object.hasOwn(installations, assistant.installation)) {
        throw new Error('The synthetic Generated Explain installation is not configured in the processing API.');
    }
    const tls = certFile && keyFile ? { cert: await readFile(certFile), key: await readFile(keyFile) } : undefined;
    const mediaEnabled = process.env.RAYESH_ENABLE_SYNTHETIC_MEDIA_WORKER === '1';
    const manifest = process.env.RAYESH_MEDIA_FIXTURE_MANIFEST;
    if (mediaEnabled && !manifest) {
        throw new Error('The local media route requires an approved fixture manifest.');
    }
    const mediaRecordings = mediaEnabled && manifest ? await loadMediaFixture(manifest) : undefined;
    const policy = process.env.RAYESH_DAILY_ADMISSION_POLICY_JSON;
    const pool = new pg.Pool({ connectionString: database, max: 10, connectionTimeoutMillis: 5000 });
    pool.on('error', () => console.error('Processing API database connection was interrupted.'));
    try {
        await initialize(pool);
        const workloads = new Set<Workload>();
        if (process.env.RAYESH_ENABLE_SYNTHETIC_QUIZ_WORKER === '1') {
            workloads.add('quiz');
        }
        if (mediaRecordings) {
            workloads.add('media');
        }
        const jobs = new ProcessingJobs(pool, policy === undefined ? undefined : JSON.parse(policy));
        await jobs.pruneErasureMetadata();
        const server = createProcessingServer(jobs, installations as Record<string, string>, {
            tls, workloads, mediaRecordings, assistantProvider: assistant?.provider, assistantInstallation: assistant?.installation,
        });
        server.listen(port, host);
        await once(server, 'listening');
        console.info('Processing API is listening.');

        let pruning: Promise<void> | undefined;
        const maintenance = setInterval(() => {
            pruning ??= jobs.pruneErasureMetadata().catch(() => {
                console.error('Processing could not prune expired erasure metadata.');
            }).finally(() => { pruning = undefined; });
        }, 60_000).unref();
        const stop = () => server.close();
        process.once('SIGINT', stop);
        process.once('SIGTERM', stop);
        try {
            await once(server, 'close');
        } finally {
            clearInterval(maintenance);
            await pruning;
        }
    } finally {
        await pool.end();
    }
}

main().catch(() => {
    console.error('Processing API could not start or stopped unexpectedly. Check service and database configuration.');
    process.exitCode = 1;
});
