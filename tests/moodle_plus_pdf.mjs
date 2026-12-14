import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { once } from 'node:events';
import { createServer, request } from 'node:http';
import { createGateway } from '../gateway/server.mjs';
import { login } from './fixtures/moodle_login.mjs';

const [origin, course, container, moodleUpstream, notebookApi] = process.argv.slice(2);
const secret = process.env.MOODLE_PLUS_MOODLE_SECRET;
const password = process.env.MOODLE_PLUS_TEST_NOTEBOOK_PASSWORD;
assert.ok(origin && course && container && moodleUpstream && notebookApi && secret && password);
const notebook = `notebook:pdf-fixture-${Date.now()}`;
const transformationId = 'transformation:pdf-fixture';
const fileUrl = action => `${origin}/local/aiquizgen/moodleplus_files.php?courseid=${course}&action=${action}`;
const outputs = action => `${origin}/local/aiquizgen/moodleplus_outputs.php?courseid=${course}&action=${action}`;
const fixture = (mode, input) => execFileSync('docker', [
  'exec', '-i', '-u', 'www-data', container, 'php', '/tmp/moodleplus-files-fixture.php', '/var/www/html/config.php', mode,
], { input });
const corpus = path => execFileSync('git', ['show', `c9585ba:.scratch/rayesh-architecture-audit/materials/pdf/${path}`], { maxBuffer: 12 * 1024 * 1024 });
const servers = [];

async function listen(server) {
  servers.push(server);
  server.listen(0, '127.0.0.1');
  await once(server, 'listening');
  return `http://127.0.0.1:${server.address().port}`;
}

async function receive(response, status = 200) {
  const body = await response.text();
  assert.equal(response.status, status, `${new URL(response.url).pathname} ${body.slice(0, 160)}`);
  assert.match(response.headers.get('cache-control') || '', /no-store/i);
  return body ? JSON.parse(body) : undefined;
}

function sendJson(res, data) {
  res.writeHead(200, { 'content-type': 'application/json' }).end(JSON.stringify(data));
}

fixture('seed');
fixture('restore-editor');
fixture('seed-pdf', corpus('mixed.pdf'));
const [teacher, coworker, student, outsider] = await Promise.all(['teacher.a', 'teacher.a2', 'student.a', 'teacher.b'].map(name => login(origin, name)));
const catalog = await receive(await fetch(fileUrl('catalog'), { headers: teacher }));
const coCatalog = await receive(await fetch(fileUrl('catalog'), { headers: coworker }));
const [pdf, text] = await Promise.all(['page-coverage.pdf', 'worksheet.txt'].map(async filename => {
  const file = catalog.files.find(item => item.filename === filename);
  assert.ok(file);
  const body = new URLSearchParams({ notebook, sesskey: catalog.sesskey, cmid: file.cmid, fileid: file.fileid, revision: file.revision });
  return (await receive(await fetch(fileUrl('attach'), { method: 'POST', headers: teacher, body }))).file;
}));
const source = { id: pdf.id, revision: pdf.revision };

let dispatched = 0;
let revokeWhilePreparing = false;
try {
  const api = await listen(createServer(async (req, res) => {
    assert.equal(req.headers.authorization, `Bearer ${password}`);
    if (req.url === '/api/moodle-internal/pdf/prepare') {
      const upstream = request(new URL(req.url, notebookApi), { method: req.method, headers: req.headers }, result => {
        if (revokeWhilePreparing) fixture('restrict');
        res.writeHead(result.statusCode, result.headers);
        result.pipe(res);
      });
      req.pipe(upstream);
      return;
    }
    if (decodeURIComponent(req.url) === `/api/notebooks/${notebook}`) return sendJson(res, { id: notebook });
    if (decodeURIComponent(req.url) === `/api/transformations/${transformationId}`) {
      return sendJson(res, { id: transformationId, title: 'PDF fixture', updated: '2026-12-13T00:00:00Z' });
    }
    assert.equal(req.url, '/api/transformations/execute');
    const body = JSON.parse(await new Response(req).text());
    assert.match(body.input_text, /Page 1:\n\n.*عدسی آبی/s);
    assert.doesNotMatch(body.input_text, /Page [23]:/);
    assert.match(body.input_text, /Folder worksheet/);
    dispatched++;
    sendJson(res, { transformation_id: transformationId, output: 'Output with selected PDF page' });
  }));
  const frontend = await listen(createServer((_, res) => res.writeHead(404).end()));
  const gateway = await listen(createGateway({ moodleUrl: origin, moodleUpstream, moodleGatewaySecret: secret,
    courses: [{ id: Number(course), frontend, api, apiPassword: password }],
  }));
  const ingress = await listen(createServer((incoming, downstream) => {
    const upstream = request(new URL(incoming.url, gateway), { method: incoming.method,
      headers: { ...incoming.headers, host: new URL(origin).host } }, response => {
      downstream.writeHead(response.statusCode, response.headers);
      response.pipe(downstream);
    });
    incoming.pipe(upstream);
  }));
  const base = `${ingress}/moodle-plus/courses/${course}/api`;
  const post = (path, session, body) => fetch(`${base}/${path}`, {
    method: 'POST', headers: { ...session, origin, 'content-type': 'application/json' }, body: JSON.stringify(body),
  });
  const preview = (session = coworker, token = coCatalog.sesskey, ref = source) => post('moodle/pdf/prepare', session, { notebook, sesskey: token, source: ref });
  const run = (pages, includePdf = true) => post('moodle/transformations/run', coworker, {
    notebook, transformationId, sesskey: coCatalog.sesskey, sources: [pdf.id, text.id], pdfs: includePdf ? [{ ...source, pages }] : [],
  });
  const manifest = await receive(await preview());
  assert.deepEqual(manifest.pages.map(page => [page.number, page.status]), [[1, 'readable'], [2, 'unprocessed'], [3, 'blank']]);
  assert.equal(manifest.revision, source.revision);
  assert.deepEqual(await receive(await preview()), manifest);
  await receive(await preview(coworker, 'invalid'), 403);
  await receive(await preview(coworker, coCatalog.sesskey, { ...source, revision: '0'.repeat(40) }), 404);
  await receive(await preview(student), 403);
  await receive(await preview(outsider), 403);
  await receive(await post('moodle-internal/pdf/prepare', teacher, {}), 404);
  const native = await fetch(outputs('pdf'), {
    method: 'POST', headers: { ...teacher, 'content-type': 'application/json' }, body: JSON.stringify({ notebook, sesskey: catalog.sesskey, source }),
  });
  await receive(native, 403);
  await receive(await run([1], false), 415);
  await receive(await run([1, 1]), 400);
  await receive(await run([1, 2]), 422);
  await receive(await run([3]), 422);
  assert.equal(dispatched, 0);
  const saved = (await receive(await run([1]), 201)).output;
  const open = outputs('read') + `&${new URLSearchParams({ notebook, id: saved.id })}`;
  const read = (await receive(await fetch(open, { headers: teacher }))).output;
  assert.deepEqual(read.pdfSources, [{ ...source, profile: 'pdfium-v2', pages: [1] }]);
  assert.equal(read.text, 'Output with selected PDF page');
  assert.equal(dispatched, 1);

  revokeWhilePreparing = true;
  await receive(await preview(), 404);
  revokeWhilePreparing = false;
  await receive(await fetch(open, { headers: coworker }), 404);
  await receive(await fetch(open, { headers: teacher }));
  fixture('restore');
  fixture('seed-pdf', corpus('digital.pdf'));
  await receive(await preview(), 404);
  await receive(await fetch(open, { headers: teacher }), 404);
  console.log('Verified mixed PDF coverage, explicit page selection, stored provenance, and access and revision changes.');
} finally {
  fixture('restore');
  fixture('seed-pdf', corpus('mixed.pdf'));
  for (const server of servers) {
    server.close();
    server.closeAllConnections();
  }
}
