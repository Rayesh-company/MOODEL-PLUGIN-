import { setTimeout as delay } from 'node:timers/promises';
import pg from 'pg';
import { initialize, ProcessingJobs } from './jobs.ts';
import { loadMediaFixture, runMediaJob } from './media-worker.ts';
import { runQuizJob } from './quiz-worker.ts';

async function main(): Promise<void> {
    const database = process.env.RAYESH_DATABASE_URL;
    const workload = process.argv[2] ?? 'quiz';
    const manifest = process.env.RAYESH_MEDIA_FIXTURE_MANIFEST;
    if (!database || (workload !== 'quiz' && workload !== 'media') || (workload === 'quiz'
            ? process.env.RAYESH_ENABLE_SYNTHETIC_QUIZ_WORKER !== '1'
            : process.env.RAYESH_ENABLE_SYNTHETIC_MEDIA_WORKER !== '1' || !manifest)) {
        throw new Error('The selected local processing worker must be explicitly enabled.');
    }
    const recordings = workload === 'media' && manifest ? await loadMediaFixture(manifest) : null;

    const shutdown = new AbortController();
    const stop = () => shutdown.abort();
    process.once('SIGTERM', stop);
    process.once('SIGINT', stop);
    const pool = new pg.Pool({ connectionString: database, max: 2, connectionTimeoutMillis: 5000 });
    pool.on('error', () => console.error('Processing worker database connection was interrupted.'));

    try {
        await initialize(pool);
        const jobs = new ProcessingJobs(pool);
        console.info(`Synthetic ${workload} worker is running.`);
        while (!shutdown.signal.aborted) {
            try {
                if (!await (recordings ? runMediaJob(jobs, recordings) : runQuizJob(jobs))) {
                    await delay(250, undefined, { signal: shutdown.signal });
                }
            } catch {
                if (!shutdown.signal.aborted) {
                    console.error('Processing worker could not finish its current cycle.');
                    await delay(1000, undefined, { signal: shutdown.signal }).catch(() => {});
                }
            }
        }
    } finally {
        await pool.end();
    }
}

main().catch(() => {
    console.error('Processing worker could not start or stopped unexpectedly. Check worker and database configuration.');
    process.exitCode = 1;
});
