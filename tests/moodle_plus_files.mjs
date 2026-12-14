import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { login } from './fixtures/moodle_login.mjs';

// Run only on a disposable two-course Moodle fixture with native synthetic files.
const [origin, courseA, courseB, docker] = process.argv.slice(2);
assert.ok(origin && courseA && courseB && docker, 'Pass the fixture origin, both course IDs, and disposable Docker container name.');
const notebook = `notebook:fixture-${Date.now()}`;
function fixture(action) {
  execFileSync('docker', ['exec', '-u', 'www-data', docker, 'php', '/tmp/moodleplus-files-fixture.php', '/var/www/html/config.php', action]);
}
async function request(action, session = {}, options = {}) {
  const { course = courseA, query = {}, post } = options;
  const params = new URLSearchParams({ courseid: course, action, ...query });
  return fetch(`${origin}/local/aiquizgen/moodleplus_files.php?${params}`, {
    redirect: 'manual', headers: session,
    ...(post && { method: 'POST', body: new URLSearchParams(post) }),
  });
}
async function json(response, status = 200) {
  assert.equal(response.status, status, new URL(response.url).search);
  assert.match(response.headers.get('cache-control') || '', /no-store/i);
  return response.json();
}
const [teacher, coworker, student, outsider] = await Promise.all(['teacher.a', 'teacher.a2', 'student.a', 'teacher.b'].map(u => login(origin, u)));
fixture('seed');
const catalog = await json(await request('catalog', teacher));
const geometry = catalog.files.find(item => item.filename === 'geometry.txt');
const worksheet = catalog.files.find(item => item.filename === 'worksheet.txt');
assert.ok(geometry && worksheet, 'Native File and nested Folder file appear in the catalog');
assert.equal(worksheet.path, '/Week 1/');
assert.ok(!catalog.files.some(item => item.filename === 'other.txt'));
assert.equal((await request('catalog', outsider)).status, 403);
assert.equal((await request('catalog', student)).status, 403);
assert.equal((await request('catalog')).status, 401);

const input = file => ({ notebook, cmid: file.cmid, fileid: file.fileid, revision: file.revision, sesskey: catalog.sesskey });
assert.equal((await request('attach', teacher, { post: { ...input(geometry), sesskey: 'invalid' } })).status, 403);
const coworkerCatalog = await json(await request('catalog', coworker));
const [creation, repeat] = await Promise.all([
  request('attach', teacher, { post: input(geometry) }),
  request('attach', coworker, { post: { ...input(geometry), sesskey: coworkerCatalog.sesskey } }),
]);
const first = await json(creation);
const duplicate = await json(repeat);
assert.equal(duplicate.file.id, first.file.id, 'Retry returns the existing reference');
const folderFile = await json(await request('attach', teacher, { post: input(worksheet) }));
const geometryRef = { id: first.file.id };
const folderRef = { id: folderFile.file.id };
assert.equal((await json(await request('list', coworker, { query: { notebook } }))).files.length, 2);
assert.equal((await json(await request('preview', coworker, { query: geometryRef }))).text, 'مجموع زاویه‌های مثلث');
const download = await request('download', coworker, { query: geometryRef });
assert.equal(download.status, 200);
assert.match(download.headers.get('cache-control'), /no-store/i);
assert.match(download.headers.get('content-disposition'), /attachment/i);
assert.equal(await download.text(), 'مجموع زاویه‌های مثلث');
assert.equal((await request('download', outsider, { course: courseB, query: geometryRef })).status, 404);
const outsideFiles = await json(await request('catalog', outsider, { course: courseB }));
const outsideFile = outsideFiles.files.find(file => file.filename === 'other.txt');
assert.ok(outsideFile);
assert.equal((await request('attach', teacher, { post: input(outsideFile) })).status, 404);

fixture('restrict');
try {
  const limited = await json(await request('list', coworker, { query: { notebook } }));
  assert.deepEqual(limited.files.map(file => file.id), [folderFile.file.id]);
  assert.equal((await request('preview', coworker, { query: geometryRef })).status, 404);
  assert.equal((await request('download', coworker, { query: geometryRef })).status, 404);
  assert.equal((await request('download', coworker, { query: folderRef })).status, 200);
  assert.equal((await request('download', teacher, { query: geometryRef })).status, 200);
} finally {
  fixture('restore');
}
fixture('replace');
assert.equal((await request('download', teacher, { query: geometryRef })).status, 404);
assert.equal((await request('attach', teacher, { post: input(geometry) })).status, 404);
const next = await json(await request('catalog', teacher));
const replacement = next.files.find(item => item.filename === 'geometry.txt');
assert.notEqual(replacement.revision, geometry.revision);
const fresh = await json(await request('attach', teacher, { post: input(replacement) }));
assert.equal((await json(await request('preview', teacher, { query: { id: fresh.file.id } }))).text, 'Replacement revision');
await json(await request('detach', teacher, { post: { id: fresh.file.id, sesskey: next.sesskey } }));
assert.equal((await request('download', teacher, { query: { id: fresh.file.id } })).status, 404);
assert.ok((await json(await request('catalog', teacher))).files.some(file => file.fileid === replacement.fileid));
console.log('Verified native File and Folder imports, shared references, exact bytes, permission withdrawal and replacement.');
