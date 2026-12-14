import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { once } from 'node:events';
import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import { setTimeout as delay } from 'node:timers/promises';
import { login } from './fixtures/moodle_login.mjs';

const [origin, course, container, recording, port] = process.argv.slice(2);
assert.ok(origin && course && container && recording && port, 'Pass the local Moodle origin, course, container, M4A fixture, and local provider port.');
const base = `${origin}/moodle-plus/courses/${course}/api`;
const files = action => `${origin}/local/aiquizgen/moodleplus_files.php?courseid=${course}&action=${action}`;
const outputs = action => `${origin}/local/aiquizgen/moodleplus_outputs.php?courseid=${course}&action=${action}`;
const fixture = (mode, input) => execFileSync('docker', [
  'exec', '-i', '-u', 'www-data', container, 'php', '/tmp/moodleplus-files-fixture.php', '/var/www/html/config.php', mode,
], { input });
const tag = Date.now();
const geminiModel = `gemini-fixture-${tag}`;
const summaryModel = `summary-fixture-${tag}`;
const providerCalls = [];
const transformationInputs = [];
let failSecond = true;
let revokeAfterFirst = false;

function send(res, value, status = 200) {
  res.writeHead(status, { 'content-type': 'application/json' }).end(JSON.stringify(value));
}

const provider = createServer(async (req, res) => {
  const body = await new Response(req).json();
  if (req.url === `/v1beta/models/${geminiModel}:generateContent`) {
    assert.equal(req.headers['x-goog-api-key'], 'local-media-fixture-key');
    const audio = body.contents[0].parts[1].inlineData;
    const wav = Buffer.from(audio.data, 'base64');
    assert.equal(audio.mimeType, 'audio/wav');
    assert.equal(wav.toString('ascii', 0, 4), 'RIFF');
    assert.equal(wav.readUInt32LE(24), 16000);
    assert.equal(wav.readUInt16LE(22), 1);
    assert.equal(body.generationConfig.responseMimeType, 'application/json');
    const first = wav.length > 1_000_000;
    providerCalls.push(first ? 0 : 60000);
    if (!first && failSecond) return send(res, {}, 503);
    if (first && revokeAfterFirst) fixture('restrict');
    const segments = first ? [{ startMs: 58556, endMs: 60000, text: 'بخش اول فارسی', language: 'fa' }]
      : [{ startMs: 0, endMs: 1445, text: 'second clip English', language: 'en' }];
    return send(res, { candidates: [{ finishReason: 'STOP', content: { parts: [{ text: JSON.stringify({ segments }) }] } }] });
  }
  assert.equal(req.url, '/v1/chat/completions');
  assert.equal(body.model, summaryModel);
  transformationInputs.push(JSON.stringify(body.messages));
  send(res, { id: 'moodle-media-fixture', object: 'chat.completion', model: summaryModel, created: 1,
    choices: [{ index: 0, message: { role: 'assistant', content: 'Synthetic media Transformation result' }, finish_reason: 'stop' }],
  });
});

async function payload(response, status = 200) {
  const body = await response.text();
  assert.equal(response.status, status, `${new URL(response.url).pathname} ${body.slice(0, 180)}`);
  return body ? JSON.parse(body) : undefined;
}

async function until(load, condition) {
  for (let attempt = 0; attempt < 75; attempt++) {
    const value = await load();
    if (condition(value)) return value;
    await delay(250);
  }
  assert.fail('Timed out waiting for fixture state');
}

provider.listen(Number(port), '127.0.0.1');
await once(provider, 'listening');
const providerUrl = `http://127.0.0.1:${port}`;
const cleanup = [];
let admin;
let oldModel;
let changedDefault = false;
function api(session, path, body, method = 'POST') {
  return fetch(`${base}${path}`, { method, headers: { ...session, origin, 'content-type': 'application/json' },
    ...(body === undefined ? {} : { body: JSON.stringify(body) }),
  });
}

try {
  fixture('seed');
  fixture('restore-editor');
  fixture('seed-media', await readFile(recording));
  const [teacher, coworker, student, owner] = await Promise.all(['teacher.a', 'teacher.a2', 'student.a', 'admin'].map(name => login(origin, name)));
  admin = owner;
  oldModel = (await payload(await api(admin, '/models/defaults', undefined, 'GET'))).default_speech_to_text_model;
  const credential = await payload(await api(admin, '/credentials', { name: geminiModel, provider: 'google',
    modalities: ['speech_to_text'], base_url: providerUrl, api_key: 'local-media-fixture-key' }), 201);
  cleanup.unshift(`/credentials/${encodeURIComponent(credential.id)}`);
  const model = await payload(await api(admin, '/models', { name: geminiModel, provider: 'google', type: 'speech_to_text', credential: credential.id }));
  cleanup.unshift(`/models/${encodeURIComponent(model.id)}`);
  await payload(await api(admin, '/models/defaults', { default_speech_to_text_model: model.id }, 'PUT'));
  changedDefault = true;
  const languageCredential = await payload(await api(admin, '/credentials', { name: summaryModel, provider: 'openai_compatible',
    modalities: ['language'], base_url: `${providerUrl}/v1`, api_key: 'fixture-only-summary' }), 201);
  cleanup.unshift(`/credentials/${encodeURIComponent(languageCredential.id)}`);
  const modelRecord = await payload(await api(admin, '/models', { name: summaryModel, provider: 'openai_compatible', type: 'language', credential: languageCredential.id }));
  cleanup.unshift(`/models/${encodeURIComponent(modelRecord.id)}`);
  const definition = await payload(await api(admin, '/transformations', { name: `recording-${tag}`, title: `Fixture recording ${tag}`,
    description: 'Synthetic timed transcript', prompt: 'Summarize the fixture.', model_id: modelRecord.id }));
  cleanup.unshift(`/transformations/${encodeURIComponent(definition.id)}`);
  const book = await payload(await api(teacher, '/notebooks', { name: `Recording fixture ${tag}` }));
  const notebook = book.id;
  const [catalog, coCatalog] = await Promise.all([teacher, coworker].map(async actor => payload(await fetch(files('catalog'), { headers: actor }))));
  const chosen = catalog.files.find(item => item.filename === 'clip-coverage.m4a');
  assert.ok(chosen);
  const linked = (await payload(await fetch(files('attach'), { method: 'POST', headers: teacher, body: new URLSearchParams({
    notebook, sesskey: catalog.sesskey, cmid: chosen.cmid, fileid: chosen.fileid, revision: chosen.revision,
  }) }))).file;
  const source = { id: linked.id, revision: linked.revision };
  const get = (actor = teacher, token = catalog.sesskey) => api(actor, '/moodle/media/status', { notebook, sesskey: token, source });
  const start = () => api(teacher, '/moodle/media/prepare', { notebook, sesskey: catalog.sesskey, source });
  await payload(await get(student), 403);
  await payload(await get(), 200);
  await payload(await start(), 202);
  const partial = await until(async () => payload(await get(coworker, coCatalog.sesskey)), info => info.phase === 'partial');
  assert.equal(partial.completedMs, 60000);
  assert.equal(partial.durationMs, 65622);
  assert.deepEqual(partial.clips.map(clip => clip.state), ['complete', 'failed']);
  assert.deepEqual(providerCalls, [0, 60000, 60000]);
  assert.equal(partial.clips[0].segments[0].language, 'fa');
  const run = selection => api(teacher, '/moodle/transformations/run', { notebook, sesskey: catalog.sesskey,
    sources: [source.id], recordings: [{ ...source, run: partial.run, ...selection }], transformationId: definition.id,
  });
  await payload(await run({ clips: [60000] }), 422);
  const generated = (await payload(await run({ clips: [0] }), 201)).output;
  assert.equal(transformationInputs.length, 1);
  assert.match(transformationInputs[0], /00:00:58\.556.*بخش اول فارسی/s);
  assert.doesNotMatch(transformationInputs[0], /second clip English/);
  const readUrl = outputs('read') + `&${new URLSearchParams({ notebook, id: generated.id })}`;
  const saved = (await payload(await fetch(readUrl, { headers: coworker }))).output;
  assert.deepEqual(saved.mediaSources, [{ ...source, profile: 'gemini-wav-v1', mediaRun: partial.run, clips: [0] }]);

  failSecond = false;
  const queued = (await payload(await run({ wait: true }), 202)).queued;
  await payload(await api(coworker, '/moodle/transformations/run', { queued }), 404);
  const job = await until(async () => payload(await api(teacher, '/moodle/transformations/run', { queued })), value => value.phase !== 'queued');
  assert.deepEqual(job, { phase: 'complete' });
  const full = await payload(await get());
  assert.equal(full.phase, 'complete');
  assert.deepEqual(providerCalls, [0, 60000, 60000, 60000]);
  assert.equal(full.clips[1].segments[0].startMs, 60000);
  assert.match(transformationInputs[1], /00:01:00\.000.*second clip English/s);

  const secondBook = await payload(await api(teacher, '/notebooks', { name: `Revocation fixture ${tag}` }));
  const secondLink = (await payload(await fetch(files('attach'), { method: 'POST', headers: teacher, body: new URLSearchParams({
    notebook: secondBook.id, sesskey: catalog.sesskey, cmid: chosen.cmid, fileid: chosen.fileid, revision: chosen.revision,
  }) }))).file;
  const secondSource = { id: secondLink.id, revision: secondLink.revision };
  revokeAfterFirst = true;
  await payload(await api(coworker, '/moodle/media/prepare', { notebook: secondBook.id, sesskey: coCatalog.sesskey, source: secondSource }), 202);
  const stopped = await until(async () => payload(await api(teacher, '/moodle/media/status', {
    notebook: secondBook.id, sesskey: catalog.sesskey, source: secondSource,
  })), info => info.phase === 'partial');
  assert.deepEqual(stopped.clips.map(clip => clip.state), ['complete', 'pending']);
  assert.deepEqual(providerCalls, [0, 60000, 60000, 60000, 0]);
  revokeAfterFirst = false;
  fixture('restore');

  await payload(await api(admin, `/credentials/${encodeURIComponent(credential.id)}`, { api_key: 'rotated-fixture-key' }, 'PUT'));
  const changed = await payload(await get());
  assert.notEqual(changed.run, full.run);
  assert.equal(changed.phase, 'waiting');
  fixture('restrict');
  await payload(await get(coworker, coCatalog.sesskey), 404);
  await payload(await fetch(readUrl, { headers: coworker }), 404);
  await payload(await fetch(readUrl, { headers: teacher }));
  console.log('Verified real Moodle and Open Notebook, local Gemini transport, missing-clip retry, exact timing and provenance, queued generation, and permission withdrawal.');
} finally {
  fixture('restore');
  if (admin) {
    if (changedDefault) await api(admin, '/models/defaults', { default_speech_to_text_model: oldModel ?? null }, 'PUT');
    for (const resource of cleanup) await api(admin, resource, undefined, 'DELETE');
  }
  provider.close();
  provider.closeAllConnections();
}
