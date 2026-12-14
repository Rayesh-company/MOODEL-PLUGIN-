import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { setTimeout as delay } from 'node:timers/promises';
import { login } from './fixtures/moodle_login.mjs';

const [origin, course] = process.argv.slice(2);
assert.ok(origin && course);
assert.equal(new URL(origin).hostname, '127.0.0.1');
const api = `${origin}/moodle-plus/courses/${course}/api`;
const headers = await login(origin, 'teacher.a');
const path = 'c9585ba:.scratch/rayesh-architecture-audit/extraction/confirmation';
const pdf = execFileSync('git', ['show', `${path}.pdf`]);
const gold = JSON.parse(execFileSync('git', ['show', `${path}-gold.json`], { encoding: 'utf8' }));
const words = text => text.replace(/\u200c/g, '').replace(/\s+/g, ' ').trim();

async function request(path, options = {}) {
  const response = await fetch(api + path, { ...options, headers: { ...headers, origin } });
  assert.ok(response.ok, `${options.method ?? 'GET'} ${path}: ${response.status}`);
  return response.json();
}

const form = new FormData();
form.set('type', 'upload');
form.set('file', new Blob([pdf], { type: 'application/pdf' }), 'Persian extraction fixture.pdf');
form.set('embed', 'false');
form.set('async_processing', 'true');
const uploaded = await request('/sources', { method: 'POST', body: form });
const sourcePath = `/sources/${encodeURIComponent(uploaded.id)}`;
try {
  let state;
  for (let attempt = 0; attempt < 75; attempt++) {
    state = await request(sourcePath + '/status');
    if (['completed', 'failed'].includes(state.status)) break;
    await delay(400);
  }
  assert.equal(state.status, 'completed', 'PDF preparation should complete');
  const source = await request(sourcePath);
  const text = words(source.full_text);
  for (const phrase of [...gold.sentences, ...gold.rows, gold.formula]) {
    assert.ok(text.includes(words(phrase)), `Missing extract in logical reading order: ${phrase}`);
  }
  const positions = gold.column_order.map(phrase => text.indexOf(words(phrase)));
  assert.deepEqual(positions, [...positions].sort((a, b) => a - b));
  console.log('Direct PDF upload preserved Persian sentences, table rows, formulas and column order.');
} finally {
  await request(sourcePath, { method: 'DELETE' });
}
