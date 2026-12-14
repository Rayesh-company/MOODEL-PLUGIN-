import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createServer, request } from 'node:http';
import { once } from 'node:events';
import { login } from './fixtures/moodle_login.mjs';
import { createGateway } from '../gateway/server.mjs';

// Real Moodle permission checks and a disposable Open Notebook API transport fixture.
const [origin, course, container, moodleUpstream] = process.argv.slice(2);
assert.ok(origin && course && container && moodleUpstream, 'Pass the public origin, course, Moodle container, and private Moodle origin.');
const secret = process.env.MOODLE_PLUS_MOODLE_SECRET;
assert.ok(secret, 'Set the disposable Moodle gateway secret.');
const notebook = `notebook:provenance-${Date.now()}`;
const transformationId = 'transformation:fixture';
const output = 'Derived output based on geometry and worksheet';
const local = action => `${origin}/local/aiquizgen/moodleplus_outputs.php?courseid=${course}&action=${action}`;
const imports = action => `${origin}/local/aiquizgen/moodleplus_files.php?courseid=${course}&action=${action}`;
const fixture = mode => execFileSync('docker', ['exec','-u','www-data',container,'php','/tmp/moodleplus-files-fixture.php','/var/www/html/config.php',mode]);
const servers = [];
async function listen(server) {
  servers.push(server);
  server.listen(0, '127.0.0.1');
  await once(server, 'listening');
  return `http://127.0.0.1:${server.address().port}`;
}
async function receive(res, status = 200) {
  const body = await res.text();
  assert.equal(res.status, status, `${new URL(res.url).pathname} ${body.slice(0, 120)}`);
  assert.match(res.headers.get('cache-control') || '', /no-store/i);
  return body;
}
const [teacher, coworker] = await Promise.all(['teacher.a', 'teacher.a2'].map(user => login(origin, user)));
fixture('seed');
const catalog = JSON.parse(await receive(await fetch(imports('catalog'), { headers: teacher })));
const chosen = ['geometry.txt', 'worksheet.txt'].map(filename => catalog.files.find(file => file.filename === filename));
assert.ok(chosen.every(Boolean));
const linked = [];
for (const file of chosen) {
  const form = new URLSearchParams({ notebook, cmid: file.cmid, fileid: file.fileid, revision: file.revision, sesskey: catalog.sesskey });
  const response = await fetch(imports('attach'), { method: 'POST', headers: teacher, body: form });
  linked.push(JSON.parse(await receive(response)).file);
}
const ids = linked.map(file => file.id);
const pick = `&${new URLSearchParams({ notebook, id: ids[0] })}`;
const prepared = JSON.parse(await receive(await fetch(local('prepared') + pick, { headers: coworker })));
assert.equal(prepared.text, 'مجموع زاویه‌های مثلث');
assert.equal(prepared.revision, linked[0].revision);

let runs = 0;
let providerBehavior = 'success';
let definitionRevision = '2026-12-12T00:00:00Z';
try {
  const frontend = await listen(createServer((req, res) => res.writeHead(404).end()));
  const api = await listen(createServer(async (req, res) => {
    assert.equal(req.headers.authorization, 'Bearer fixture-private-provider');
    if (req.method === 'GET' && decodeURIComponent(req.url) === `/api/notebooks/${notebook}`) {
      res.writeHead(200, { 'content-type': 'application/json' }).end(JSON.stringify({ id: notebook }));
      return;
    }
    if (req.method === 'GET') {
      assert.equal(decodeURIComponent(req.url), `/api/transformations/${transformationId}`);
      if (providerBehavior === 'revoke-before') fixture('restrict');
      res.writeHead(200, { 'content-type': 'application/json' }).end(JSON.stringify({ id: transformationId, title: 'Fixture summary', updated: definitionRevision }));
      return;
    }
    assert.equal(req.url, '/api/transformations/execute');
    const chunks = [];
    for await (const chunk of req) chunks.push(chunk);
    const payload = JSON.parse(Buffer.concat(chunks).toString());
    if (providerBehavior === 'folder-only') assert.doesNotMatch(payload.input_text, /مجموع زاویه‌های مثلث/);
    else assert.match(payload.input_text, /مجموع زاویه‌های مثلث/);
    assert.match(payload.input_text, /Folder worksheet/);
    assert.equal(payload.model_id, undefined);
    assert.equal(payload.transformation_id, transformationId);
    runs++;
    if (providerBehavior === 'revoke') fixture('restrict');
    if (providerBehavior === 'edited') definitionRevision = '2026-12-12T00:01:00Z';
    if (providerBehavior === 'fail') {
      res.writeHead(500).end('private upstream detail');
      return;
    }
    const body = providerBehavior === 'folder-only' ? 'Derived output based on the worksheet' : output;
    res.writeHead(200, { 'content-type': 'application/json' }).end(JSON.stringify({ output: body, transformation_id: transformationId, model_id: 'model:fixture' }));
  }));
  const gateway = await listen(createGateway({ moodleUrl: origin, moodleUpstream, moodleGatewaySecret: secret,
    courses: [{ id: Number(course), frontend, api, apiPassword: 'fixture-private-provider' }],
  }));
  const ingress = await listen(createServer((incoming, downstream) => {
    const upstream = request(gateway, { path: incoming.url, method: incoming.method,
      headers: { ...incoming.headers, host: new URL(origin).host } }, response => {
      downstream.writeHead(response.statusCode, response.headers);
      response.on('error', () => downstream.destroy());
      response.pipe(downstream);
    });
    incoming.pipe(upstream);
  }));
  const coCatalog = JSON.parse(await receive(await fetch(imports('catalog'), { headers: coworker })));
  const start = (session, token, body = {}) => fetch(`${ingress}/moodle-plus/courses/${course}/api/moodle/transformations/run`, {
    method: 'POST', headers: { ...session, origin, 'content-type': 'application/json' },
    body: JSON.stringify({ notebook, sources: ids, transformationId, sesskey: token, ...body }),
  });
  const options = { method: 'POST', headers: { ...teacher, origin, 'content-type': 'application/json' },
    body: JSON.stringify({ notebook, sources: ids, sesskey: catalog.sesskey }) };
  assert.equal((await fetch(local('store'), options)).status, 403, 'Only the private gateway may store a result');
  assert.equal((await start(teacher, 'invalid')).status, 403);
  assert.equal((await start(teacher, catalog.sesskey, { notebook: 'notebook:different' })).status, 404);
  assert.equal(runs, 0);
  const result = JSON.parse(await receive(await start(teacher, catalog.sesskey), 201)).output;
  const resultQuery = `&${new URLSearchParams({ notebook, id: result.id })}`;
  assert.equal(JSON.parse(await receive(await fetch(local('read') + resultQuery, { headers: coworker }))).output.text, output);
  const download = await fetch(local('download') + resultQuery, { headers: coworker });
  assert.match(download.headers.get('content-disposition'), /attachment/i);
  assert.equal(await receive(download), output);

  fixture('restrict');
  try {
    await receive(await fetch(local('prepared') + pick, { headers: coworker }), 404);
    await receive(await fetch(local('read') + resultQuery, { headers: coworker }), 404);
    await receive(await fetch(local('download') + resultQuery, { headers: coworker }), 404);
    assert.equal((await start(coworker, coCatalog.sesskey)).status, 404);
    assert.equal(runs, 1);
    await receive(await fetch(local('read') + resultQuery, { headers: teacher }));
  } finally { fixture('restore'); }

  providerBehavior = 'revoke-before';
  try {
    await receive(await start(coworker, coCatalog.sesskey), 404);
    assert.equal(runs, 1, 'The provider should stay idle if access changes before dispatch');
  } finally { fixture('restore'); }

  providerBehavior = 'revoke';
  assert.equal((await start(coworker, coCatalog.sesskey)).status, 404, 'Recheck permissions after the provider runs');
  fixture('restore');
  providerBehavior = 'edited';
  await receive(await start(teacher, catalog.sesskey), 409);
  providerBehavior = 'fail';
  assert.ok(!(await receive(await start(teacher, catalog.sesskey), 502)).includes('private upstream detail'));
  const list = `&${new URLSearchParams({ notebook })}`;
  assert.equal(JSON.parse(await receive(await fetch(local('list') + list, { headers: teacher }))).outputs.length, 1);
  fixture('restrict');
  providerBehavior = 'folder-only';
  const folderOutput = JSON.parse(await receive(await start(coworker, coCatalog.sesskey, { sources: [ids[1]] }), 201)).output;
  const folderQuery = `&${new URLSearchParams({ notebook, id: folderOutput.id })}`;
  assert.deepEqual(JSON.parse(await receive(await fetch(local('list') + list, { headers: coworker }))).outputs.map(item => item.id), [folderOutput.id]);
  fixture('restore');
  fixture('replace');
  await receive(await fetch(local('read') + folderQuery, { headers: coworker }));
  await receive(await fetch(local('prepared') + pick, { headers: teacher }), 404);
  await receive(await fetch(local('read') + resultQuery, { headers: teacher }), 404);
  console.log('Prepared text, multi-source output access, mid-run revocation, provider failure, and revision replacement passed.');
} finally {
  fixture('restore');
  await Promise.all(servers.map(server => new Promise(resolve => server.close(resolve))));
}
