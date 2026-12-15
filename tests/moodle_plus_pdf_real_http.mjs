// Read-only live checks for the original course 2 files.
import assert from 'node:assert/strict';
import { login } from './fixtures/moodle_login.mjs';

const [origin, notebook, ...ids] = process.argv.slice(2);
assert.ok(origin && notebook && ids.length === 2, 'Supply Moodle origin, test notebook and the two linked source IDs');
const auth = await login(origin, 'teacher.a');
const catalog = await fetch(origin + '/local/aiquizgen/moodleplus_files.php?courseid=2&action=catalog', {
  headers: auth,
});
assert.equal(catalog.status, 200);
const { sesskey } = await catalog.json();
assert.ok(sesskey);
const inputs = [
  { id: Number(ids[0]), revision: '2cbe57b7d5140dce94815e5c441a80c8aae6d99e', pages: 200, text: 200 },
  { id: Number(ids[1]), revision: 'cb70fd767c609621ed75bc44b7af96f7fd3840d3', pages: 40, text: 0 },
];
for (const sample of inputs) {
  const { id, revision } = sample;
  const start = performance.now();
  const response = await fetch(origin + '/moodle-plus/courses/2/api/moodle/pdf/prepare', {
    method: 'POST', headers: { ...auth, origin, 'Content-Type': 'application/json' },
    signal: AbortSignal.timeout(55_000),
    body: JSON.stringify({ notebook, sesskey, source: { id, revision } }),
  });
  assert.equal(response.status, 200);
  const manifest = await response.json();
  const report = { id, profile: manifest.profile, pageCount: manifest.pageCount,
    status: Object.groupBy(manifest.pages, p => p.reason || p.status),
    textPages: manifest.pages.filter(p => p.text?.trim()).length, elapsedMs: Math.round(performance.now()-start) };
  report.status = Object.fromEntries(Object.entries(report.status).map(([key, entries]) => [key, entries.length]));
  console.log(JSON.stringify(report));
  assert.equal(manifest.revision, revision);
  assert.equal(manifest.issue, undefined);
  assert.equal(manifest.pageCount, sample.pages);
  assert.equal(manifest.pages.length, sample.pages);
  assert.equal(report.textPages, sample.text);
  assert.ok(manifest.pages.every((page, n) => page.number === n + 1));
  assert.equal(report.status.interrupted, undefined);
}
