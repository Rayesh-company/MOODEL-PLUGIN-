import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { once } from 'node:events';
import { createServer } from 'node:http';
import { randomUUID } from 'node:crypto';
import { readFile } from 'node:fs/promises';
import { performance } from 'node:perf_hooks';
import { setTimeout as delay } from 'node:timers/promises';
import { login } from './fixtures/moodle_login.mjs';

const [origin, course, container, samplePath] = process.argv.slice(2);
assert.ok(origin && course && container && samplePath, 'Pass the disposable Moodle origin, course, container and synthetic mixed-language M4A.');
assert.equal(new URL(origin).hostname, '127.0.0.1');
assert.match(container, /^moodleplus-/);
const base = `${origin}/moodle-plus/courses/${course}/api`;
const files = action => `${origin}/local/aiquizgen/moodleplus_files.php?courseid=${course}&action=${action}`;
const maxPdfBytes = (process.env.MOODLE_PLUS_PDF_STREAM === '1' ? 100 : 12) * 1024 * 1024;
const maxMediaBytes = 64 * 1024 * 1024;
const maximumDuration = 30 * 60 * 1000;
const maxPages = 500;
const round = value => Math.round(value * 10) / 10;

function fixture(mode, type, input) {
  return execFileSync('docker', ['exec', '-i', '-u', 'www-data', container, 'php', '-d', 'memory_limit=384M',
    '/tmp/moodleplus-files-fixture.php', '/var/www/html/config.php', mode, ...(type ? [type] : [])], { input });
}

/** Use ordinary PDF objects and an optional padding comment before the cross-reference table. */
function blankPdf(pages, exactBytes) {
  const objects = [
    '<< /Type /Catalog /Pages 2 0 R >>',
    `<< /Type /Pages /Count ${pages} /Kids [${Array.from({ length: pages }, (_, index) => `${index + 3} 0 R`).join(' ')}] >>`,
    ...Array.from({ length: pages }, () => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 72 72] >>'),
  ];
  const parts = ['%PDF-1.4\n'];
  let offset = parts[0].length;
  const records = objects.map((body, index) => {
    const record = `${String(offset).padStart(10, '0')} 00000 n \n`;
    const object = `${index + 1} 0 obj\n${body}\nendobj\n`;
    parts.push(object);
    offset += object.length;
    return record;
  });
  const xref = `xref\n0 ${objects.length + 1}\n0000000000 65535 f \n${records.join('')}trailer\n<< /Size ${objects.length + 1} /Root 1 0 R >>\nstartxref\n`;
  const trailerOffset = exactBytes ? exactBytes - xref.length - String(exactBytes).length - '\n%%EOF\n'.length : offset;
  const paddingSize = trailerOffset - offset;
  const padding = Buffer.alloc(paddingSize, ' ');
  if (paddingSize) {
    padding[0] = '%'.charCodeAt(0);
    padding[padding.length - 1] = '\n'.charCodeAt(0);
  }
  const output = Buffer.concat([Buffer.from(parts.join('')), padding, Buffer.from(`${xref}${trailerOffset}\n%%EOF\n`)]);
  if (exactBytes) assert.equal(output.length, exactBytes);
  return output;
}

/** Silent PCM with an optional RIFF JUNK chunk to reach an exact upload size. */
function silentWav(milliseconds, rate, exactBytes) {
  const pcmLength = Math.floor(milliseconds * rate / 1000) * 2;
  const padding = exactBytes ? exactBytes - pcmLength - 44 : 0;
  assert.ok(padding === 0 || (padding >= 8 && padding % 2 === 0));
  const output = Buffer.alloc(44 + pcmLength + padding);
  output.write('RIFF', 0);
  output.writeUInt32LE(output.length - 8, 4);
  output.write('WAVEfmt ', 8);
  output.writeUInt32LE(16, 16);
  output.writeUInt16LE(1, 20);
  output.writeUInt16LE(1, 22);
  output.writeUInt32LE(rate, 24);
  output.writeUInt32LE(rate * 2, 28);
  output.writeUInt16LE(2, 32);
  output.writeUInt16LE(16, 34);
  if (padding) {
    output.write('JUNK', 36);
    output.writeUInt32LE(padding - 8, 40);
  }
  output.write('data', 36 + padding);
  output.writeUInt32LE(pcmLength, 40 + padding);
  return output;
}

async function payload(response, statuses = [200]) {
  const body = await response.text();
  assert.ok(statuses.includes(response.status), `${new URL(response.url).pathname} ${response.status} ${body.slice(0, 100)}`);
  return body ? JSON.parse(body) : undefined;
}

function api(session, path, body, method = 'POST') {
  return fetch(`${base}${path}`, { method, headers: { ...session, origin, 'content-type': 'application/json' },
    ...(body === undefined ? {} : { body: JSON.stringify(body) }),
  });
}

async function until(load, condition, deadline = 100_000) {
  const start = performance.now();
  do {
    const result = await load();
    if (condition(result)) return result;
    await delay(350);
  } while (performance.now() - start < deadline);
  assert.fail('Timed out waiting for the local qualification job');
}

const span = [];
const timings = {};
async function time(name, task) {
  const start = performance.now();
  const value = await task();
  timings[name] = round(performance.now() - start);
  return value;
}

function summary(samples) {
  const sorted = [...samples].sort((a, b) => a - b);
  const median = (sorted[Math.floor((sorted.length - 1) / 2)] + sorted[Math.floor(sorted.length / 2)]) / 2;
  return { count: sorted.length, medianMs: round(median),
    p95Ms: round(sorted[Math.ceil(sorted.length * 0.95) - 1]), maxMs: round(sorted.at(-1)) };
}

async function sampleTraffic(teacher) {
  const one = async url => {
    const start = performance.now();
    const response = await fetch(url, { headers: teacher });
    assert.equal(response.status, 200);
    await response.arrayBuffer();
    return performance.now() - start;
  };
  return Promise.all([one(`${origin}/course/view.php?id=${course}`), one(`${base}/notebooks`)]);
}

const standIn = `gemini-qualification-${randomUUID().slice(0, 8)}`;
const chatStandIn = standIn.replace('gemini', 'luna');
const calls = [];
const provider = createServer(async (req, res) => {
  const body = await new Response(req).json();
  if (req.url === '/v1/chat/completions') {
    assert.equal(body.model, chatStandIn);
    assert.equal(body.stream, true);
    assert.equal(req.headers.authorization, 'Bearer disposable-chat-qualification');
    res.writeHead(200, { 'content-type': 'text/event-stream' });
    const chunk = (delta, finish_reason) => res.write(`data: ${JSON.stringify({ id: 'moodle-plus-local-stream',
      object: 'chat.completion.chunk', created: 1, model: chatStandIn, choices: [{ index: 0, delta, finish_reason }],
    })}\n\n`);
    // The pinned graph holds a tagless opening while it checks for a reasoning preamble.
    chunk({ role: 'assistant', content: '<think>Synthetic private reasoning</think>بخش اول پاسخ ' }, null);
    await delay(350);
    chunk({ content: 'بخش دوم' }, null);
    chunk({}, 'stop');
    res.end('data: [DONE]\n\n');
    return;
  }
  assert.equal(req.url, `/v1beta/models/${standIn}:generateContent`);
  assert.equal(req.headers['x-goog-api-key'], 'disposable-local-qualification');
  const inline = body.contents[0].parts[1].inlineData;
  const wav = Buffer.from(inline.data, 'base64');
  assert.equal(inline.mimeType, 'audio/wav');
  assert.equal(wav.readUInt32LE(24), 16000);
  assert.equal(wav.readUInt16LE(22), 1);
  const first = wav.length > 1_000_000;
  calls.push({ first, bytes: wav.length });
  await delay(1200);
  const segments = first ? [{ startMs: 58556, endMs: 60000, text: 'متن آزمون محلی', language: 'fa' }]
    : [{ startMs: 0, endMs: 1445, text: 'Local test transcript', language: 'en' }];
  res.writeHead(200, { 'content-type': 'application/json' }).end(JSON.stringify({ candidates: [{
    finishReason: 'STOP', content: { parts: [{ text: JSON.stringify({ segments }) }] },
  }] }));
});

/** Time actual downstream events to catch an ingress or adapter buffering the response. */
async function checkChat(teacher, modelId, notebook) {
  const session = await payload(await api(teacher, '/chat/sessions', { notebook_id: notebook, title: 'Deployment stream fixture', model_override: modelId }));
  const start = performance.now();
  const response = await api(teacher, '/chat/execute/stream', {
    session_id: session.id, message: 'A synthetic streamed Moodle chat', context: { sources: [], notes: [] }, model_override: modelId,
  });
  assert.equal(response.status, 200);
  assert.match(response.headers.get('content-type'), /text\/event-stream/);
  assert.equal(response.headers.get('x-accel-buffering'), 'no');
  const decoder = new TextDecoder();
  const events = [];
  let buffer = '';
  for await (const chunk of response.body) {
    buffer += decoder.decode(chunk, { stream: true });
    let end;
    while ((end = buffer.indexOf('\n\n')) !== -1) {
      const frame = buffer.slice(0, end);
      buffer = buffer.slice(end + 2);
      if (frame.startsWith('data: ')) events.push({ ...JSON.parse(frame.slice(6)), arrivalMs: performance.now() - start });
    }
  }
  const tokens = events.filter(event => event.type === 'token');
  const complete = events.find(event => event.type === 'complete');
  assert.ok(tokens.length >= 2, JSON.stringify(events));
  assert.equal(complete?.content, 'بخش اول پاسخ بخش دوم');
  assert.ok(tokens.every(token => !token.content.includes('Synthetic private reasoning')));
  assert.ok(tokens.at(-1).arrivalMs - tokens[0].arrivalMs >= 150, 'Downstream tokens arrive separately');
  return { tokens: tokens.length, firstMs: round(tokens[0].arrivalMs), lastMs: round(tokens.at(-1).arrivalMs),
    spreadMs: round(tokens.at(-1).arrivalMs - tokens[0].arrivalMs) };
}

let admin;
let teacher;
let notebook;
let previousSpeech;
let assigned = false;
const cleanup = [];
try {
  provider.listen(0, '127.0.0.1');
  await once(provider, 'listening');
  [admin, teacher] = await Promise.all(['admin', 'teacher.a'].map(name => login(origin, name)));
  previousSpeech = (await payload(await api(admin, '/models/defaults', undefined, 'GET'))).default_speech_to_text_model;
  const baseUrl = `http://127.0.0.1:${provider.address().port}`;
  const auth = await payload(await api(admin, '/credentials', { name: standIn, provider: 'google',
    modalities: ['speech_to_text'], base_url: baseUrl, api_key: 'disposable-local-qualification' }), [201]);
  cleanup.unshift(`/credentials/${encodeURIComponent(auth.id)}`);
  assert.equal(auth.base_url, baseUrl);
  const model = await payload(await api(admin, '/models', { name: standIn, type: 'speech_to_text', provider: 'google', credential: auth.id }));
  cleanup.unshift(`/models/${encodeURIComponent(model.id)}`);
  await payload(await api(admin, '/models/defaults', { default_speech_to_text_model: model.id }, 'PUT'));
  assigned = true;
  ({ id: notebook } = await payload(await api(teacher, '/notebooks', { name: `Deployment qualification ${standIn}` })));
  const chatAuth = await payload(await api(admin, '/credentials', { name: chatStandIn, provider: 'openai_compatible',
    modalities: ['language'], base_url: `${baseUrl}/v1`, api_key: 'disposable-chat-qualification' }), [201]);
  cleanup.unshift(`/credentials/${encodeURIComponent(chatAuth.id)}`);
  assert.equal(chatAuth.base_url, `${baseUrl}/v1`);
  const chatModel = await payload(await api(admin, '/models', { name: chatStandIn, type: 'language', provider: 'openai_compatible', credential: chatAuth.id }));
  cleanup.unshift(`/models/${encodeURIComponent(chatModel.id)}`);
  const chat = await checkChat(teacher, chatModel.id, notebook);
  fixture('qualification-clean');
  fixture('qualification-file', 'pdf-at-limit', blankPdf(maxPages, maxPdfBytes));
  fixture('qualification-file', 'pdf-over-bytes', blankPdf(maxPages, maxPdfBytes + 1));
  fixture('qualification-file', 'pdf-over-pages', blankPdf(maxPages + 1));
  fixture('qualification-file', 'pdf-mixed', execFileSync('git', ['show', 'c9585ba:.scratch/rayesh-architecture-audit/materials/pdf/mixed.pdf'], { maxBuffer: maxPdfBytes }));
  const maxRecording = silentWav(maximumDuration, 16000, maxMediaBytes);
  fixture('qualification-file', 'media-at-limit', maxRecording);
  fixture('qualification-file', 'media-over-bytes', Buffer.concat([maxRecording, Buffer.alloc(1)]));
  fixture('qualification-file', 'media-over-duration', silentWav(maximumDuration + 25, 8000));
  fixture('qualification-file', 'media-mixed', await readFile(samplePath));
  const catalog = await payload(await fetch(files('catalog'), { headers: teacher }));
  async function attach(filename) {
    const file = catalog.files.find(item => item.filename === `qualification-${filename}`);
    assert.ok(file, `Expected fixture ${filename} in the course catalog`);
    const body = new URLSearchParams({ notebook, sesskey: catalog.sesskey, cmid: file.cmid, fileid: file.fileid, revision: file.revision });
    const linked = (await payload(await fetch(files('attach'), { method: 'POST', headers: teacher, body }))).file;
    return { notebook, sesskey: catalog.sesskey, source: { id: linked.id, revision: linked.revision } };
  }
  const inputs = {};
  for (const name of ['mixed.pdf', 'limit.pdf', 'over-bytes.pdf', 'over-pages.pdf', 'mixed.m4a', 'limit.wav', 'over-bytes.wav', 'over-duration.wav']) {
    inputs[name] = await attach(name);
  }

  const pdf = (name, statuses) => api(teacher, '/moodle/pdf/prepare', inputs[name]).then(response => payload(response, statuses));
  const media = (action, name, statuses) => api(teacher, `/moodle/media/${action}`, inputs[name]).then(response => payload(response, statuses));
  const waitForMedia = name => until(() => media('status', name), result => ['complete', 'failed', 'partial'].includes(result.phase));
  await sampleTraffic(teacher);
  const baseline = [];
  for (let index = 0; index < 12; index++) baseline.push(await sampleTraffic(teacher));

  await pdf('over-bytes.pdf', [413]);
  const excessivePages = await pdf('over-pages.pdf');
  assert.equal(excessivePages.issue, 'page-limit');
  assert.equal(excessivePages.pageCount, maxPages + 1);
  await media('prepare', 'over-bytes.wav', [413]);
  await media('prepare', 'over-duration.wav', [202]);
  const excessiveDuration = await waitForMedia('over-duration.wav');
  assert.equal(excessiveDuration.issue, 'duration-limit');

  let sampling = true;
  const workloadStarted = Date.now();
  const traffic = (async () => {
    while (sampling) {
      span.push(await sampleTraffic(teacher));
      await delay(100);
    }
  })();
  try {
    const mixedStart = performance.now();
    await media('prepare', 'mixed.m4a', [202]);
    const limitStart = performance.now();
    await media('prepare', 'limit.wav', [202]);
    const mixed = await time('mixedPdfMs', () => pdf('mixed.pdf'));
    assert.deepEqual(mixed.pages.map(page => page.status), ['readable', 'unprocessed', 'blank']);
    const full = await time('boundedPdfMs', () => pdf('limit.pdf'));
    assert.equal(full.pageCount, 100);
    assert.ok(full.pages.every(page => page.status === 'blank'));
    const transcribed = await waitForMedia('mixed.m4a');
    timings.mixedMediaElapsedMs = round(performance.now() - mixedStart);
    assert.equal(transcribed.phase, 'complete');
    assert.equal(transcribed.durationMs, 65622);
    assert.equal(transcribed.clips[1].segments[0].startMs, 60000);
    const limit = await waitForMedia('limit.wav');
    timings.boundedMediaElapsedMs = round(performance.now() - limitStart);
    assert.equal(limit.phase, 'complete');
    assert.equal(limit.durationMs, maximumDuration);
    assert.equal(limit.clips.length, 30);
    assert.ok(limit.clips.every(clip => clip.state === 'complete' && clip.segments.length === 0));
    assert.deepEqual(calls.map(call => call.first), [true, false]);
  } finally {
    sampling = false;
    await traffic;
  }
  console.log(JSON.stringify({ baseline: { moodle: summary(baseline.map(row => row[0])), notebookApi: summary(baseline.map(row => row[1])) },
    concurrent: { moodle: summary(span.map(row => row[0])), notebookApi: summary(span.map(row => row[1])) },
    workloadWindow: { startEpochMs: workloadStarted, endEpochMs: Date.now() }, timings, chat, geminiStandInBytes: calls.map(call => call.bytes),
    verified: { pdfBytes: maxPdfBytes, pdfPages: maxPages, mediaBytes: maxMediaBytes, mediaDurationMs: maximumDuration },
  }, null, 2));
} finally {
  if (teacher && notebook) await api(teacher, `/notebooks/${encodeURIComponent(notebook)}`, undefined, 'DELETE');
  fixture('qualification-clean');
  if (admin) {
    if (assigned) await api(admin, '/models/defaults', { default_speech_to_text_model: previousSpeech ?? null }, 'PUT');
    for (const resource of cleanup) await api(admin, resource, undefined, 'DELETE');
  }
  provider.close();
  provider.closeAllConnections();
}
