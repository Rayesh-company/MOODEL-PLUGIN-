import { once } from 'node:events';
import { readFile } from 'node:fs/promises';
import pg from 'pg';
import { createProcessingServer } from '../../src/api.ts';
import type { AssistantProvider } from '../../src/assistant.ts';
import { initialize, ProcessingJobs } from '../../src/jobs.ts';

const database = process.env.RAYESH_DATABASE_URL;
const credential = process.env.RAYESH_FIXTURE_PROCESSING_SECRET;
const cert = process.env.RAYESH_TLS_CERT_FILE;
const key = process.env.RAYESH_TLS_KEY_FILE;
const target = database && new URL(database);
if (!target || target.hostname !== '127.0.0.1' || target.pathname !== '/rayesh_processing_fixture' ||
    !/^\-c search_path=rayesh_explain_[a-f0-9]+$/.test(target.searchParams.get('options') ?? '') ||
    !credential || !cert || !key) {
    throw new Error('Use an isolated Generated Explain fixture database schema and TLS credentials.');
}

const provider: AssistantProvider = {
    async generate(request) {
        if (request.question !== 'برداشت کوتاه این متن آموزشی چیست؟' || request.evidence[0]?.text !== 'بخش آزمایشی 0') {
            throw new Error('No controlled response for this synthetic question.');
        }
        return {
            schemaVersion: 1, language: 'fa', decision: 'answer',
            directAnswer: { text: 'این پاسخ کوتاه آزمایشی است.', evidenceIds: ['E1'] },
            explanation: [{ text: 'این توضیح بر بخش تأییدشدهٔ متن تکیه دارد.', evidenceIds: ['E1'] }],
            example: null, clarifyingQuestion: null, limitations: [],
        };
    },
    async verify(blocks) {
        return blocks.map(({ blockId, excerpts }) => ({
            blockId, verdict: excerpts[0]?.text === 'بخش آزمایشی 0' ? 'supported' : 'unsupported',
        }));
    },
};

const pool = new pg.Pool({ connectionString: database });
try {
    await initialize(pool);
    const tls = { cert: await readFile(cert), key: await readFile(key) };
    const server = createProcessingServer(new ProcessingJobs(pool), { explain_fixture: credential }, { tls, assistantProvider: provider });
    server.listen(18447, '0.0.0.0');
    await once(server, 'listening');
    process.once('SIGINT', () => server.close());
    process.once('SIGTERM', () => server.close());
    console.info('Controlled Generated Explain fixture is listening.');
    await once(server, 'close');
} finally {
    await pool.end();
}
