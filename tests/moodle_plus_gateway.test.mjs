import assert from 'node:assert/strict';
import { createServer, request } from 'node:http';
import { once } from 'node:events';
import { setTimeout as sleep } from 'node:timers/promises';
import test from 'node:test';
import { createGateway } from '../gateway/server.mjs';

const origin = 'http://moodle.example.test';
const prefix = (id) => `/moodle-plus/courses/${id}`;
const revoked = new Set();
const calls = [];

async function listen(t, server) {
  server.listen(0, '127.0.0.1');
  await once(server, 'listening');
  t.after(() => new Promise(resolve => server.close(resolve)));
  return `http://127.0.0.1:${server.address().port}`;
}

async function stack(t) {
  const moodle = await listen(t, createServer((req, res) => {
    assert.equal(req.headers.host, 'moodle.example.test');
    const url = new URL(req.url, origin);
    assert.equal(url.pathname, '/local/aiquizgen/moodleplus_access.php');
    const id = url.searchParams.get('courseid');
    const scope = url.searchParams.get('scope');
    const cookie = req.headers.cookie;
    if (!cookie) return res.writeHead(401).end();
    if (cookie === 'session=offline') return res.writeHead(503).end();
    const course = ['session=teacher-a', 'session=coteacher-a'].includes(cookie) ? '2'
      : cookie === 'session=teacher-b' ? '3' : null;
    const allowed = scope === 'administration' ? cookie === 'session=admin' : course === id && !revoked.has(cookie);
    res.writeHead(allowed ? 204 : 403).end();
  }));

  const courses = [];
  for (const id of [2, 3]) {
    const frontend = await listen(t, createServer((req, res) => {
      calls.push({ id, source: 'frontend', url: req.url, headers: req.headers });
      res.writeHead(200, { 'set-cookie': 'upstream=private' }).end(`frontend ${id}`);
    }));
    const api = await listen(t, createServer(async (req, res) => {
      const buffers = [];
      for await (const chunk of req) buffers.push(chunk);
      calls.push({ id, source: 'api', url: req.url, headers: req.headers, body: Buffer.concat(buffers).toString() });
      if (req.url === '/api/chat/execute/stream?slow=1') {
        res.writeHead(200, { 'content-type': 'text/event-stream' });
        res.write('data: first\n\n');
        const finish = setTimeout(() => res.end('data: withheld\n\n'), 5600);
        res.on('close', () => clearTimeout(finish));
        return;
      }
      if (req.url === '/api/chat/execute/stream') {
        res.writeHead(200, { 'content-type': 'text/event-stream' });
        res.write('data: first\n\n');
        await sleep(220);
        return res.end('data: last\n\n');
      }
      if (req.url.endsWith('/download')) {
        res.writeHead(206, { 'content-range': 'bytes 1-3/8', 'content-disposition': 'attachment; filename="course.txt"' });
        return res.end('abc');
      }
      res.writeHead(200, { 'content-type': 'application/json' }).end(JSON.stringify({ course: id }));
    }));
    courses.push({ id, frontend, api, apiPassword: `test-private-transport-${id}` });
  }
  const config = { moodleUrl: origin, moodleUpstream: moodle, legacyCourseId: 2, courses };
  const gateway = await listen(t, createGateway(config));
  const ingress = await listen(t, createServer((incoming, downstream) => {
    const upstream = request(gateway, { path: incoming.url, method: incoming.method,
      headers: { ...incoming.headers, host: 'moodle.example.test' } }, response => {
      downstream.writeHead(response.statusCode, response.headers);
      response.on('error', () => downstream.destroy());
      response.pipe(downstream);
    });
    incoming.pipe(upstream);
  }));
  async function get(path, session, overrides = {}) {
    const { headers = {}, ...options } = overrides;
    const response = await fetch(ingress + path, { redirect: 'manual', ...options,
      headers: { ...(session && { cookie: `session=${session}` }), ...headers } });
    return response;
  }
  return { get, config };
}

test('student assistant transport is private and forwards only to the selected course', async t => {
  const { get, config } = await stack(t);
  const key = 'course-fixture-internal-only'.repeat(2);
  const gateway = await listen(t, createGateway({ ...config, moodleGatewaySecret: key }));
  const path = '/moodle-plus/internal/assistant/3/ask';
  const send = headers => fetch(gateway + path, { method: 'POST', headers, body: '{}' });
  const headers = { 'x-moodle-plus-secret': key };
  assert.equal((await send({})).status, 403);
  assert.equal((await send({ ...headers, cookie: 'session=student' })).status, 403);
  assert.equal((await send({ ...headers, origin })).status, 403);
  assert.equal((await get(prefix(3) + '/api/moodle-internal/assistant/ask', 'teacher-b', {
    method: 'POST', headers: { origin },
  })).status, 404);
  assert.deepEqual(await (await send(headers)).json(), { course: 3 });
  assert.equal(calls.at(-1).url, '/api/moodle-internal/assistant/ask');
  assert.equal(calls.at(-1).headers['x-moodle-plus-secret'], undefined);
  assert.equal(calls.at(-1).headers.authorization, 'Bearer test-private-transport-3');
  const streamed = path.replace(/ask$/, 'pdf-prepare');
  const uploadHeaders = { ...headers, 'content-type': 'application/pdf', 'x-moodle-source-digest': 'a'.repeat(40),
    'x-moodle-pdf-notebook': 'notebook:scoped', 'x-moodle-pdf-source': 'file:52' };
  const upload = extra => fetch(gateway + streamed, { method: 'POST', headers: extra, body: '%PDF-1.4' });
  assert.equal((await upload({ ...uploadHeaders, origin })).status, 403);
  assert.equal((await upload({ ...uploadHeaders, cookie: 'session=student' })).status, 403);
  assert.equal((await upload(uploadHeaders)).status, 200);
  assert.equal(calls.at(-1).url, '/api/moodle-internal/pdf/prepare-stream?assistant_only=1');
  assert.equal(calls.at(-1).headers['x-moodle-pdf-notebook'], 'notebook:scoped');
  assert.equal(calls.at(-1).body, '%PDF-1.4');
});

test('isolates course requests and rechecks session access', async t => {
  const { get } = await stack(t);
  const path = `${prefix(2)}/api/notebooks`;
  assert.deepEqual(await (await get(path, 'teacher-a')).json(), { course: 2 });
  assert.deepEqual(await (await get(path, 'coteacher-a')).json(), { course: 2 });
  assert.deepEqual(await (await get(`${prefix(3)}/api/notebooks`, 'teacher-b')).json(), { course: 3 });
  assert.equal((await get(path, 'teacher-b')).status, 403);
  assert.equal((await get(path, 'student')).status, 403);
  assert.equal((await get(path, 'offline')).status, 502);
  assert.equal((await get(path)).status, 401);
  assert.equal((await get(`${prefix(2)}/notebooks`, null, { headers: { 'sec-fetch-dest': 'document' } })).headers.get('location'), '/login/index.php');
  assert.equal((await get('/moodle-plus/notebooks', 'teacher-a')).headers.get('location'), `${prefix(2)}/notebooks`);
  assert.equal((await get('/moodle-plus/notebooks', 'teacher-b')).status, 403);
  revoked.add('session=coteacher-a');
  try {
    assert.equal((await get(path, 'coteacher-a')).status, 403);
    assert.equal((await get(path, 'teacher-a')).status, 200);
  } finally {
    revoked.delete('session=coteacher-a');
  }
});

test('separates management operations from profile selection and use', async t => {
  const { get } = await stack(t);
  const root = prefix(2);
  const post = { method: 'POST', headers: { origin }, body: '{}' };
  const update = { ...post, method: 'PUT' };
  assert.equal((await get(`${root}/transformations`, 'teacher-a')).status, 403);
  assert.equal((await get(`${root}/transformations`, 'admin')).status, 200);
  assert.equal((await get(`${root}/api/transformations`, 'teacher-a')).status, 200);
  assert.equal((await get(`${root}/api/transformations/execute`, 'teacher-a', post)).status, 200);
  assert.equal((await get(`${root}/api/transformations`, 'teacher-a', post)).status, 403);
  assert.equal((await get(`${root}/api/transformations`, 'admin', post)).status, 200);
  assert.equal((await get(`${root}/api/models/defaults`, 'teacher-a', update)).status, 403);
  assert.equal((await get(`${root}/api/credentials`, 'teacher-a')).status, 403);
  assert.equal((await get(`${root}/api/credentials`, 'admin')).status, 200);
  assert.equal((await get(`${root}/api/unknown`, 'admin')).status, 404);
  assert.equal((await get(`${root}/api/notebooks`, 'admin')).status, 403);
  const teacherConfig = await (await get(`${root}/config`, 'teacher-a')).json();
  assert.equal(teacherConfig.apiUrl, `${origin}${root}`);
  assert.equal(teacherConfig.canManage, false);
  assert.equal(teacherConfig.canOperate, true);
  assert.equal(teacherConfig.courseUrl, '/course/view.php?id=2');
  const adminConfig = await (await get(`${root}/config`, 'admin')).json();
  assert.equal(adminConfig.canManage, true);
  assert.equal(adminConfig.canOperate, false);
});

test('authenticates prefixed assets and safely forwards uploads, downloads and streams', async t => {
  const { get } = await stack(t);
  const root = prefix(2);
  const asset = `${root}/_next/static/chunk.js`;
  assert.equal((await get(asset)).status, 401);
  const frontend = await get(asset, 'teacher-a', { headers: { authorization: 'client-value' } });
  assert.equal(await frontend.text(), 'frontend 2');
  assert.equal(frontend.headers.get('set-cookie'), null);
  const assetCall = calls.find(call => call.url === asset);
  assert.equal(assetCall.headers.cookie, undefined);
  assert.equal(assetCall.headers.authorization, undefined);

  const uploadPath = `${root}/api/sources`;
  const file = new FormData();
  file.append('file', new Blob(['fixture contents']), 'course.txt');
  assert.equal((await get(uploadPath, 'teacher-a', { method: 'POST', body: file })).status, 403);
  const upload = await get(uploadPath, 'teacher-a', {
    method: 'POST', body: file, headers: { origin, authorization: 'client-value' },
  });
  assert.equal(upload.status, 200);
  const uploadCall = calls.findLast(call => call.url === '/api/sources');
  assert.match(uploadCall.body, /fixture contents/);
  assert.match(uploadCall.headers['content-type'], /^multipart\/form-data; boundary=/);
  assert.equal(uploadCall.headers.cookie, undefined);
  assert.equal(uploadCall.headers.authorization, 'Bearer test-private-transport-2');

  const download = await get(`${root}/api/sources/source%3Afixture/download`, 'teacher-a', { headers: { range: 'bytes=1-3' } });
  assert.equal(download.status, 206);
  assert.equal(download.headers.get('content-disposition'), 'attachment; filename="course.txt"');
  assert.equal(download.headers.get('cache-control'), 'no-store');
  assert.equal(await download.text(), 'abc');
  const stream = await get(`${root}/api/chat/execute/stream`, 'teacher-a', { method: 'POST', headers: { origin }, body: '{}' });
  const reader = stream.body.getReader();
  const decoder = new TextDecoder();
  assert.equal(decoder.decode((await reader.read()).value), 'data: first\n\n');
  assert.equal(decoder.decode((await reader.read()).value), 'data: last\n\n');
  assert.ok((await reader.read()).done);
});

test('preserves Next.js development navigation headers for the frontend', async t => {
  const { get } = await stack(t);
  const path = `${prefix(2)}/sources?_rsc=fixture`;
  const headers = {
    rsc: '1',
    'x-nextjs-html-request-id': 'page-fixture',
    'x-nextjs-request-id': 'a1b2c3',
    'next-hmr-refresh': '1',
  };
  assert.equal(await (await get(path, 'teacher-a', { headers })).text(), 'frontend 2');
  const navigation = calls.findLast(call => call.url === path);
  for (const [name, value] of Object.entries(headers)) {
    assert.equal(navigation.headers[name], value, name);
  }

  assert.equal((await get(`${prefix(2)}/api/sources`, 'teacher-a', { headers })).status, 200);
  const apiCall = calls.findLast(call => call.source === 'api' && call.url === '/api/sources');
  assert.equal(apiCall.headers['x-nextjs-request-id'], undefined);
  assert.equal(apiCall.headers['x-nextjs-html-request-id'], undefined);
  assert.equal(apiCall.headers['next-hmr-refresh'], undefined);
});

test('closes an open stream when the Moodle session loses access', async t => {
  const { get } = await stack(t);
  const response = await get(`${prefix(2)}/api/chat/execute/stream?slow=1`, 'coteacher-a', {
    method: 'POST', headers: { origin }, body: '{}',
  });
  const reader = response.body.getReader();
  assert.equal(new TextDecoder().decode((await reader.read()).value), 'data: first\n\n');
  revoked.add('session=coteacher-a');
  try {
    await assert.rejects(reader.read());
  } finally {
    revoked.delete('session=coteacher-a');
  }
});

test('rejects duplicate course upstreams in deployment configuration', async t => {
  const { config } = await stack(t);
  const [a, b] = config.courses;
  assert.throws(() => createGateway({ ...config, courses: [a, { ...b, api: a.api }] }), /unique/i);
  assert.throws(() => createGateway({ ...config, courses: [a, { ...b, id: a.id }] }), /unique/i);
});
