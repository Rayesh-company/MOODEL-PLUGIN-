import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import { once } from 'node:events';
import { createServer } from 'node:http';
import { readFile } from 'node:fs/promises';
import { setTimeout as delay } from 'node:timers/promises';
import { login } from './fixtures/moodle_login.mjs';

const [origin, course, container] = process.argv.slice(2);
assert.ok(origin && course && container, 'Pass the local Moodle origin, course, and container.');
const base = `${origin}/moodle-plus/courses/${course}/api`;
const files = action => `${origin}/local/aiquizgen/moodleplus_files.php?courseid=${course}&action=${action}`;
const fixture = (script, mode, ...args) => execFileSync('docker', [
  'exec', '-u', 'www-data', container, 'php', `/tmp/moodleplus-${script}-fixture.php`, '/var/www/html/config.php', mode, ...args,
], { encoding: 'utf8' });
const tag = Date.now();
const modelName = `quiz-fixture-${tag}`;
const speechModel = `gemini-quiz-fixture-${tag}`;
const title = `Moodle Quiz fixture ${tag}`;
const questions = [
  { qtype: 'multichoice', questiontext: 'یک گزینه را انتخاب کنید.', answers: [{ text: 'اول', iscorrect: true }, { text: 'دوم', iscorrect: false }] },
  { qtype: 'truefalse', questiontext: 'درستی این عبارت را بررسی کنید.', correctanswer: false },
  { qtype: 'shortanswer', questiontext: 'نام شکل چیست؟', acceptedanswers: ['مثلث', 'سه‌گوش'] },
  { qtype: 'essay', questiontext: 'ارتباط زوایا را توضیح دهید.', rubric: 'یک امتیاز برای توضیح رابطه.' },
  { qtype: 'match', questiontext: 'هر عبارت را به پاسخ وصل کنید.', pairs: [
    { question: 'یک', answer: '۱' }, { question: 'دو', answer: '۲' }, { question: 'سه', answer: '۳' },
  ] },
  { qtype: 'ordering', questiontext: 'عددها را به ترتیب بنویسید.', items: ['یک', 'دو', 'سه'] },
];
const calls = [];
let invalid = true;
const provider = createServer(async (req, res) => {
  const body = await new Response(req).json();
  if (req.url === `/v1beta/models/${speechModel}:generateContent`) {
    const wav = Buffer.from(body.contents[0].parts[1].inlineData.data, 'base64');
    const text = wav.length > 1_000_000 ? 'بازهٔ اول گفتار' : 'Unselected second clip';
    res.writeHead(200, { 'content-type': 'application/json' }).end(JSON.stringify({ candidates: [{ finishReason: 'STOP',
      content: { parts: [{ text: JSON.stringify({ segments: [{ startMs: 100, endMs: 2000, text, language: 'fa' }] }) }] },
    }] }));
    return;
  }
  assert.equal(req.url, '/v1/chat/completions');
  assert.equal(body.model, modelName);
  const text = body.messages.map(message => message.content).join('\n');
  calls.push(text);
  const generated = invalid ? questions.slice(0, 1) : text.includes('Replace this question')
    ? [{ ...questions[0], questiontext: 'سؤال جایگزین' }] : questions;
  invalid = false;
  res.writeHead(200, { 'content-type': 'application/json' }).end(JSON.stringify({
    id: 'moodle-quiz-fixture', object: 'chat.completion', model: modelName, created: 1,
    choices: [{ index: 0, message: { role: 'assistant', content: JSON.stringify({ questions: generated }) }, finish_reason: 'stop' }],
  }));
});

async function payload(response, status = 200) {
  const body = await response.text();
  assert.equal(response.status, status, `${new URL(response.url).pathname} ${body.slice(0, 220)}`);
  return body ? JSON.parse(body) : undefined;
}

function api(session, path, body, method = 'POST') {
  return fetch(`${base}${path}`, { method, headers: { ...session, origin, 'content-type': 'application/json' },
    ...(body === undefined ? {} : { body: JSON.stringify(body) }),
  });
}

async function until(load, condition) {
  for (let attempt = 0; attempt < 80; attempt++) {
    const value = await load();
    if (condition(value)) return value;
    await delay(250);
  }
  assert.fail('Timed out waiting for fixture state');
}

provider.listen(0, '127.0.0.1');
await once(provider, 'listening');
const cleanup = [];
let admin;
let previousSpeech;
let setSpeech = false;
try {
  fixture('files', 'seed');
  fixture('files', 'restore-editor');
  const destination = JSON.parse(fixture('quiz', 'seed'));
  const corpus = execFileSync('git', ['show', 'c9585ba:.scratch/rayesh-architecture-audit/materials/pdf/mixed.pdf'], { maxBuffer: 8 * 1024 * 1024 });
  execFileSync('docker', ['exec', '-i', '-u', 'www-data', container, 'php', '/tmp/moodleplus-files-fixture.php', '/var/www/html/config.php', 'seed-pdf'], { input: corpus });
  const recording = process.env.MOODLE_PLUS_ASR_SAMPLE;
  if (recording) execFileSync('docker', ['exec', '-i', '-u', 'www-data', container, 'php', '/tmp/moodleplus-files-fixture.php', '/var/www/html/config.php', 'seed-media'], { input: await readFile(recording) });
  const [teacher, coworker, student, owner] = await Promise.all(['teacher.a', 'teacher.a2', 'student.a', 'admin'].map(name => login(origin, name)));
  admin = owner;
  if (recording) {
    previousSpeech = (await payload(await api(admin, '/models/defaults', undefined, 'GET'))).default_speech_to_text_model;
    const speechCredential = await payload(await api(admin, '/credentials', { name: speechModel, provider: 'google',
      modalities: ['speech_to_text'], base_url: `http://127.0.0.1:${provider.address().port}`, api_key: 'fixture-only-quiz-asr' }), 201);
    cleanup.unshift(`/credentials/${encodeURIComponent(speechCredential.id)}`);
    assert.equal(speechCredential.base_url, `http://127.0.0.1:${provider.address().port}`);
    const speech = await payload(await api(admin, '/models', { name: speechModel, provider: 'google', type: 'speech_to_text', credential: speechCredential.id }));
    cleanup.unshift(`/models/${encodeURIComponent(speech.id)}`);
    await payload(await api(admin, '/models/defaults', { default_speech_to_text_model: speech.id }, 'PUT'));
    setSpeech = true;
  }
  const credential = await payload(await api(admin, '/credentials', { name: modelName, provider: 'openai_compatible',
    modalities: ['language'], base_url: `http://127.0.0.1:${provider.address().port}/v1`, api_key: 'fixture-only-quiz' }), 201);
  cleanup.unshift(`/credentials/${encodeURIComponent(credential.id)}`);
  const model = await payload(await api(admin, '/models', { name: modelName, provider: 'openai_compatible', type: 'language', credential: credential.id }));
  cleanup.unshift(`/models/${encodeURIComponent(model.id)}`);
  const profile = { enabled: true, count: 4, maximum: 8, difficulty: 'easy', language: 'en',
    types: ['multichoice'], allowedTypes: questions.map(item => item.qtype) };
  await payload(await api(teacher, '/transformations', { title, quiz_profile: profile }), 403);
  const definition = await payload(await api(admin, '/transformations', { name: modelName, title, description: 'Quiz fixture',
    prompt: 'Use the original Profile fixture instructions.', apply_default: true, quiz_profile: profile, model_id: model.id }));
  const profilePath = `/transformations/${encodeURIComponent(definition.id)}`;
  cleanup.unshift(profilePath);
  assert.deepEqual(definition.quiz_profile, profile);
  assert.equal(definition.apply_default, false);
  await payload(await api(coworker, profilePath, { quiz_profile: null }, 'PUT'), 403);
  const book = await payload(await api(teacher, '/notebooks', { name: title }));
  const notebook = book.id;
  const [catalog, coCatalog] = await Promise.all([teacher, coworker].map(async actor => payload(await fetch(files('catalog'), { headers: actor }))));
  async function attach(filename) {
    const chosen = catalog.files.find(item => item.filename === filename);
    assert.ok(chosen);
    return (await payload(await fetch(files('attach'), { method: 'POST', headers: teacher, body: new URLSearchParams({
      notebook, sesskey: catalog.sesskey, cmid: chosen.cmid, fileid: chosen.fileid, revision: chosen.revision,
    }) }))).file;
  }
  const linked = await attach('geometry.txt');
  const pdf = await attach('page-coverage.pdf');
  const directForm = new FormData();
  for (const [key, value] of Object.entries({ type: 'text', notebooks: JSON.stringify([notebook]), title: 'Prepared Notebook fixture',
    content: 'Direct Notebook material fixture.', transformations: '[]', async_processing: 'false', embed: 'false' })) directForm.set(key, value);
  const direct = (await payload(await fetch(`${base}/sources`, { method: 'POST', headers: { ...teacher, origin }, body: directForm }))).id;
  const selection = { sources: [linked.id, pdf.id], pdfs: [{ id: pdf.id, revision: pdf.revision, pages: [1] }], notebookSources: [direct] };
  if (recording) {
    const media = await attach('clip-coverage.m4a');
    const body = { notebook, sesskey: catalog.sesskey, source: { id: media.id, revision: media.revision } };
    await payload(await api(teacher, '/moodle/media/prepare', body), 202);
    const transcript = await until(async () => payload(await api(teacher, '/moodle/media/status', body)), value => value.phase === 'complete');
    selection.sources.push(media.id);
    selection.recordings = [{ ...body.source, run: transcript.run, clips: [0] }];
  }

  const quiz = (action, data = {}, actor = teacher, token = catalog.sesskey) =>
    api(actor, `/moodle/quiz/${action}`, { notebook, sesskey: token, ...data });
  const setup = { key: randomUUID(), profileId: definition.id, profileRevision: definition.updated,
    selection, options: { count: 6, difficulty: 'analytical', language: 'fa',
      types: questions.map(question => question.qtype), objective: 'تمرین زوایای مثلث', instructions: 'فقط متن درس' },
  };
  await payload(await quiz('list', {}, student), 403);
  await payload(await quiz('generate', { ...setup, options: { ...setup.options, count: 9 } }), 422);
  assert.equal(calls.length, 0);
  await payload(await quiz('generate', setup), 422);
  await payload(await quiz('generate', { ...setup, background: true }), 202);
  const created = (await until(async () => payload(await quiz('status', { key: setup.key })), value => value.phase === 'complete')).draft;
  assert.match(calls[1], /مجموع زاویه‌های مثلث/);
  assert.match(calls[1], /فقط متن درس/);
  assert.match(calls[1], /Direct Notebook material fixture\./);
  assert.match(calls[1], /Page 1:/);
  assert.doesNotMatch(calls[1], /Page 2:/);
  assert.equal(created.questions.length, 6);
  assert.equal(created.proof.moodle[0].revision, linked.revision);
  assert.deepEqual(created.proof.moodle[1].pages, [1]);
  assert.equal(created.proof.notebook[0].id, direct);
  if (recording) {
    assert.deepEqual(created.proof.moodle[2].clips, [0]);
    assert.match(calls[1], /00:00:00\.100.*بازهٔ اول گفتار/s);
    assert.doesNotMatch(calls[1], /Unselected second clip/);
  }
  assert.equal(created.profile.revision, definition.updated);
  assert.equal((await payload(await quiz('generate', setup))).draft.id, created.id);
  assert.equal(calls.length, 2);
  assert.deepEqual((await payload(await api(teacher, profilePath, undefined, 'GET'))).quiz_profile, profile);

  const id = created.id;
  const approve = revision => quiz('approve', { id, revision });
  await payload(await approve(created.revision));
  const revised = (await payload(await quiz('edit', { id, revision: created.revision,
    questions: created.questions.map((question, index) => index ? question : { ...question, questiontext: 'ویرایش معلم' }),
  }))).draft;
  assert.equal(revised.approved, 0);
  await payload(await approve(created.revision), 409);
  await payload(await api(admin, profilePath, { prompt: 'Later Profile instructions.', quiz_profile: { ...profile, enabled: false } }, 'PUT'));
  const regenerated = (await payload(await quiz('regenerate', { id, revision: revised.revision, index: 0 }))).draft;
  assert.equal(regenerated.questions[0].questiontext, 'سؤال جایگزین');
  assert.match(calls[2], /original Profile fixture instructions/);
  assert.doesNotMatch(calls[2], /Later Profile instructions/);
  const approved = (await payload(await approve(regenerated.revision))).draft;
  const options = await payload(await quiz('options', { id }));
  assert.ok(options.categories.some(category => category.id === destination.category));
  await payload(await quiz('options', { id }, coworker, coCatalog.sesskey), 403);
  const settings = { title, section: options.sections[0].id, category: destination.category, mode: 'graded',
    group: options.groups.some(group => group.id === destination.group) ? destination.group : 0,
    minutes: 12, attempts: 2, feedback: 'after', open: 0, close: 0, visible: true,
  };
  let staged;
  if (process.env.MOODLE_PLUS_MOODLE_SECRET) {
    staged = (await payload(await fetch(`${origin}/local/aiquizgen/moodleplus_quiz.php?courseid=${course}&action=stage`, {
      method: 'POST', headers: { ...teacher, 'content-type': 'application/json', 'x-moodle-plus-secret': process.env.MOODLE_PLUS_MOODLE_SECRET },
      body: JSON.stringify({ notebook, sesskey: catalog.sesskey, id, revision: approved.revision, settings }),
    }))).activity;
    assert.equal(staged.visible, false);
    assert.deepEqual(JSON.parse(fixture('quiz', 'inspect', String(staged.id))).slots, []);
  }
  fixture('files', 'restrict-editor');
  try {
    await payload(await quiz('publish', { id, revision: approved.revision, settings }), 404);
    if (staged) assert.equal(JSON.parse(fixture('quiz', 'inspect', String(staged.id))).visible, 0);
  } finally {
    fixture('files', 'restore-editor');
  }
  const published = (await payload(await quiz('publish', { id, revision: approved.revision, settings }))).activity;
  if (staged) assert.equal(published.id, staged.id);
  const native = JSON.parse(fixture('quiz', 'inspect', String(published.id)));
  assert.equal(native.visible, 1);
  assert.equal(native.grade, 10);
  assert.equal(native.minutes, 12);
  assert.equal(native.attempts, 2);
  assert.ok(native.feedback);
  assert.deepEqual(native.slots.map(slot => slot.qtype), questions.map(question => question.qtype));
  assert.ok(native.slots.every(slot => slot.version && Number(slot.questioncategoryid) === destination.category));
  if (settings.group) assert.equal(native.availability.c[0].id, destination.group);
  assert.equal((await payload(await quiz('publish', { id, revision: approved.revision, settings }))).activity.id, published.id);
  await payload(await quiz('publish', { id, revision: approved.revision, settings: { ...settings, attempts: 1 } }), 409);
  assert.equal((await fetch(published.url, { headers: student, redirect: 'manual' })).status, 200);
  await payload(await api(teacher, `/sources/${encodeURIComponent(direct)}`, undefined, 'DELETE'));
  await payload(await quiz('read', { id }), 404);
  console.log('Verified administrator Profiles, retry, six typed questions, revised approval, provenance, permission withdrawal, and idempotent native Quiz publication.');
} finally {
  fixture('files', 'restore-editor');
  if (admin) {
    if (setSpeech) await api(admin, '/models/defaults', { default_speech_to_text_model: previousSpeech ?? null }, 'PUT');
    for (const resource of cleanup) await api(admin, resource, undefined, 'DELETE');
  }
  provider.close();
  provider.closeAllConnections();
}
