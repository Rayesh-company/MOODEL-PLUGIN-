import assert from 'node:assert/strict';
import { randomUUID } from 'node:crypto';
import { setTimeout as delay } from 'node:timers/promises';
import { login } from './fixtures/moodle_login.mjs';

const [origin, first, second] = process.argv.slice(2);
assert.ok(origin && first && second && first !== second);
assert.equal(new URL(origin).hostname, '127.0.0.1');
const [teacher, coworker, otherTeacher, student, administrator] = await Promise.all(
  ['teacher.a', 'teacher.a2', 'teacher.b', 'student.a', 'admin'].map(name => login(origin, name)),
);
const a = `/moodle-plus/courses/${first}/api`;
const b = `/moodle-plus/courses/${second}/api`;
const cleanup = [];

function send(session, path, body, method = 'POST') {
  return fetch(`${origin}${path}`, { method, headers: { ...session, origin, 'content-type': 'application/json' },
    ...(body === undefined ? {} : { body: JSON.stringify(body) }),
  });
}

async function receive(response, expected = 200) {
  const body = await response.text();
  assert.equal(response.status, expected, `${new URL(response.url).pathname} ${body.slice(0, 100)}`);
  return body;
}

async function createNotebook(base, session, name) {
  const notebook = JSON.parse(await receive(await send(session, `${base}/notebooks`, { name })));
  cleanup.unshift({ session, path: `${base}/notebooks/${encodeURIComponent(notebook.id)}` });
  return notebook;
}

async function upload(base, session, notebook, content) {
  const body = new FormData();
  body.set('type', 'upload');
  body.set('notebooks', JSON.stringify([notebook.id]));
  body.set('transformations', '[]');
  body.set('embed', 'false');
  body.set('async_processing', 'true');
  body.set('file', new Blob([content], { type: 'text/plain' }), 'geometry.txt');
  const source = JSON.parse(await receive(await fetch(`${origin}${base}/sources`, {
    method: 'POST', headers: { ...session, origin }, body,
  })));
  cleanup.unshift({ session, path: `${base}/sources/${encodeURIComponent(source.id)}` });
  return source;
}

const suffix = randomUUID().slice(0, 8);
try {
  const [bookA, bookB] = await Promise.all([
    createNotebook(a, teacher, `Fixture A ${suffix}`), createNotebook(b, otherTeacher, `Fixture B ${suffix}`),
  ]);
  const [sourceA, sourceB] = await Promise.all([
    upload(a, teacher, bookA, 'محیط و مساحت مثلث\nSynthetic course A.'),
    upload(b, otherTeacher, bookB, 'Synthetic course B material.'),
  ]);
  const paths = [a, b].map((base, index) => `${base}/sources/${encodeURIComponent([sourceA, sourceB][index].id)}`);
  for (const [path, session, text] of [[paths[0], coworker, 'محیط و مساحت مثلث\nSynthetic course A.'], [paths[1], otherTeacher, 'Synthetic course B material.']]) {
    let status;
    for (let attempt = 0; attempt < 50; attempt++) {
      status = JSON.parse(await receive(await fetch(`${origin}${path}/status`, { headers: session }))).status;
      if (status === 'completed') break;
      assert.notEqual(status, 'failed');
      await delay(400);
    }
    assert.equal(status, 'completed');
    assert.equal(await receive(await fetch(`${origin}${path}/download`, { headers: session })), text);
  }
  await receive(await fetch(`${origin}${a}/notebooks/${encodeURIComponent(bookA.id)}`, { headers: coworker }));
  await receive(await fetch(`${origin}${b}/notebooks/${encodeURIComponent(bookA.id)}`, { headers: otherTeacher }), 404);
  await receive(await fetch(`${origin}${a}/notebooks/${encodeURIComponent(bookB.id)}`, { headers: teacher }), 404);
  await receive(await fetch(`${origin}${b}/sources/${encodeURIComponent(sourceA.id)}/download`, { headers: otherTeacher }), 404);
  await receive(await fetch(`${origin}${paths[0]}/download`, { headers: otherTeacher }), 403);
  await receive(await fetch(`${origin}${paths[0]}/status`, { headers: student }), 403);
  await receive(await send(student, `${a}/search`, { query: 'geometry' }), 403);
  await receive(await send(otherTeacher, `${a}/search`, { query: 'geometry' }), 403);
  assert.ok(sourceA.command_id, 'The asynchronous upload should return a command ID');
  const jobPath = `/commands/jobs/${encodeURIComponent(sourceA.command_id)}`;
  const sameJob = JSON.parse(await receive(await fetch(`${origin}${a}${jobPath}`, { headers: coworker })));
  assert.equal(sameJob.job_id, sourceA.command_id);
  assert.equal(sameJob.status, 'completed');
  await receive(await fetch(`${origin}${a}${jobPath}`, { headers: student }), 403);
  await receive(await fetch(`${origin}${b}${jobPath}`, { headers: otherTeacher }), 404);
  const draft = { name: `Fixture ${suffix}`, title: `Fixture ${suffix}`, description: 'Synthetic definition', prompt: 'Summarize synthetic text.' };
  await receive(await send(teacher, `${a}/transformations`, draft), 403);
  const definition = JSON.parse(await receive(await send(administrator, `${a}/transformations`, draft)));
  cleanup.unshift({ session: administrator, path: `${a}/transformations/${encodeURIComponent(definition.id)}` });
  await receive(await fetch(`${origin}${a}/transformations/${encodeURIComponent(definition.id)}`, { headers: teacher }));
  await receive(await fetch(`${origin}${b}/transformations/${encodeURIComponent(definition.id)}`, { headers: otherTeacher }), 404);
  console.log('Verified two course stacks and workers, co-teacher access, exact downloads, cross-course denial, and administrator-only Transformation writes.');
} finally {
  for (const item of cleanup) await send(item.session, item.path, undefined, 'DELETE');
}
