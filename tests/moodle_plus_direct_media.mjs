import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { once } from 'node:events';
import { createServer } from 'node:http';
import { setTimeout as delay } from 'node:timers/promises';
import { login } from './fixtures/moodle_login.mjs';

const [origin, course] = process.argv.slice(2);
assert.ok(origin && course);
assert.equal(new URL(origin).hostname, '127.0.0.1');
const api = `${origin}/moodle-plus/courses/${course}/api`;
const modelName = `gemini-direct-media-${randomUUID().slice(0, 8)}`;
const text = 'این جمله از صوت آزمایشی به دست آمد.';
const mp3 = execFileSync('ffmpeg', ['-loglevel', 'error', '-f', 'lavfi', '-i', 'sine=frequency=360:duration=3',
  '-f', 'mp3', 'pipe:1']);
const video = execFileSync('ffmpeg', ['-loglevel', 'error', '-f', 'lavfi', '-i', 'color=size=48x48:duration=3',
  '-f', 'lavfi', '-i', 'sine=frequency=360:duration=3', '-c:v', 'mpeg4', '-c:a', 'aac',
  '-movflags', 'frag_keyframe+empty_moov', '-f', 'mp4', 'pipe:1']);
let transcriptions = 0;
const server = createServer(async (request, response) => {
  if (request.url === '/recording') {
    response.writeHead(200, { 'content-type': 'audio/mpeg', 'content-length': mp3.length });
    response.end(request.method === 'HEAD' ? undefined : mp3);
    return;
  }
  if (request.url === `/v1beta/models/${modelName}:generateContent`) {
    const body = await new Response(request).json();
    assert.equal(request.headers['x-goog-api-key'], 'fixture-direct-media-only');
    assert.equal(body.contents[0].parts[1].inlineData.mimeType, 'audio/wav');
    transcriptions += 1;
    response.writeHead(200, { 'content-type': 'application/json' }).end(JSON.stringify({
      candidates: [{ finishReason: 'STOP', content: { parts: [{ text: JSON.stringify({
        segments: [{ startMs: 120, endMs: 1800, text, language: 'fa' }],
      }) }] } }],
    }));
    return;
  }
  response.writeHead(404).end();
});
server.listen(0, '127.0.0.1');
await once(server, 'listening');
const fixtureOrigin = `http://127.0.0.1:${server.address().port}`;
async function request(actor, path, method = 'GET', body) {
  const headers = { ...actor, origin, ...(body instanceof FormData ? {} : { 'content-type': 'application/json' }) };
  const response = await fetch(api + path, { method, headers, ...(body === undefined ? {} : {
    body: body instanceof FormData ? body : JSON.stringify(body),
  }) });
  assert.ok(response.ok, `${method} ${path}: ${response.status} ${response.ok ? '' : await response.text()}`);
  return response.json();
}

const sources = [];
let administrator;
let teacher;
let previous;
let credential;
let model;
let assigned = false;
try {
  [administrator, teacher] = await Promise.all(['admin', 'teacher.a'].map(name => login(origin, name)));
  previous = (await request(administrator, '/models/defaults')).default_speech_to_text_model;
  credential = await request(administrator, '/credentials', 'POST', { name: modelName, provider: 'google',
    modalities: ['speech_to_text'], base_url: fixtureOrigin, api_key: 'fixture-direct-media-only' });
  model = await request(administrator, '/models', 'POST',
    { name: modelName, type: 'speech_to_text', provider: 'google', credential: credential.id });
  await request(administrator, '/models/defaults', 'PUT', { default_speech_to_text_model: model.id });
  assigned = true;

  for (const [filename, mime, body] of [['recording.mp3', 'audio/mpeg', mp3], ['recording.mp4', 'video/mp4', video], ['link']]) {
    const form = new FormData();
    form.set('embed', 'false');
    form.set('async_processing', 'true');
    form.set('type', body ? 'upload' : 'link');
    if (body) form.set('file', new Blob([body], { type: mime }), filename);
    else form.set('url', `${fixtureOrigin}/recording`);
    const created = await request(teacher, '/sources', 'POST', form);
    const path = '/sources/' + encodeURIComponent(created.id);
    sources.push(path);
    let status;
    for (let attempt = 0; attempt < 75; attempt++) {
      status = await request(teacher, path + '/status');
      if (['completed', 'failed'].includes(status.status)) break;
      await delay(400);
    }
    assert.equal(status.status, 'completed', status.message);
    const source = await request(teacher, path);
    assert.equal(source.full_text, `[00:00:00.120–00:00:01.800] ${text}`);
  }
  assert.equal(transcriptions, 3);
  console.log('Direct MP3, MP4, and extensionless recording URLs all saved timestamped Persian transcripts.');
} finally {
  try {
    for (const path of sources) await request(teacher, path, 'DELETE');
  } finally {
    try {
      if (assigned) await request(administrator, '/models/defaults', 'PUT', { default_speech_to_text_model: previous ?? null });
      if (model) await request(administrator, '/models/' + encodeURIComponent(model.id), 'DELETE');
      if (credential) await request(administrator, '/credentials/' + encodeURIComponent(credential.id), 'DELETE');
    } finally { server.close(); }
  }
}
