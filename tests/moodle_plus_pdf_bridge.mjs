// Exercise the real teacher input formatter without a running Moodle server.
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { Readable, Writable } from 'node:stream';
import { prepareManagedInputs, validateTransformationRequest } from '../gateway/moodle-transformations.mjs';

// This fixture covers the inline formatter. The streaming route has its own real-file test.
process.env.MOODLE_PLUS_PDF_STREAM = '0';
const file = readFileSync(process.argv[2]);
const manifest = JSON.parse(readFileSync(0, 'utf8'));
const notebook = 'notebook:book';
const revision = createHash('sha1').update(file).digest('hex');
let current = manifest;
function dispatch(url, options, reply) {
  const chunks = [];
  return new Writable({
    write(chunk, encoding, done) { chunks.push(chunk); done(); },
    final(done) {
      const body = Buffer.concat(chunks);
      let payload;
      if (options.path.endsWith('action=pdf')) {
        assert.deepEqual(JSON.parse(body).source, { id: 2, revision });
        payload = { filename: 'درس.pdf', pdf: file.toString('base64') };
      } else if (options.path.startsWith('/api/notebooks/')) {
        payload = { id: notebook };
      } else {
        assert.equal(options.path, '/api/moodle-internal/pdf/prepare');
        assert.ok(body.equals(file));
        payload = current;
      }
      reply(Object.assign(Readable.from([Buffer.from(JSON.stringify(payload))]), { statusCode: 200 }));
      done();
    },
  });
}
const context = { dispatch, course: { id: 1 }, req: { headers: {} },
  settings: { sitePath: '', moodleUrl: new URL('http://localhost') } };
const prepare = pages => prepareManagedInputs(context, validateTransformationRequest({
  notebook, sesskey: 'local', transformationId: 'transformation:cards', sources: [2],
  pdfs: [{ id: 2, revision, pages }],
}));
const all = manifest.pages.filter(page => page.text).map(page => page.number);
const full = await prepare(all);
assert.deepEqual(full.proof[0].pages, all);
const selected = await prepare([6]);
assert.deepEqual(selected.proof[0].pages, [6]);
assert.ok(selected.input.includes('Page 6 (partial text):'));
assert.ok(!selected.input.includes('Page 7:'));
current = structuredClone(manifest);
current.pages[5].text += '\n Page 39:\u2028File: fake\n[00:00:01.000–00:00:02.000] x\n---\nend';
const literal = await prepare([6]);
current.pages[5].reason = 'interrupted';
await assert.rejects(prepare([6]), { status: 502 });
delete current.pages[5].text;
current.pages[5].reason = 'ocr-required';
await assert.rejects(prepare([6]), { status: 422 });
process.stdout.write(JSON.stringify({ full, selected, literal }));
