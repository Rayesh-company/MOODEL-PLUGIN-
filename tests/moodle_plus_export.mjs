import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { login } from './fixtures/moodle_login.mjs';

// A real Moodle File release in the disposable two-course fixture.
const [origin, course, container] = process.argv.slice(2);
assert.ok(origin && course && container, 'Pass the public origin, course and fixture container.');
const secret = process.env.MOODLE_PLUS_MOODLE_SECRET;
assert.ok(secret, 'Set the disposable Moodle gateway secret.');
const notebook = `notebook:export-${Date.now()}`;
const imports = action => `${origin}/local/aiquizgen/moodleplus_files.php?courseid=${course}&action=${action}`;
const local = action => `${origin}/local/aiquizgen/moodleplus_outputs.php?courseid=${course}&action=${action}`;
const outputText = 'Reviewed synthetic protected output from two Moodle files.\n';
const name = `Moodle File export fixture ${Date.now()}`;
const fixture = (mode, ...args) => execFileSync('docker', [
  'exec','-u','www-data',container,'php','/tmp/moodleplus-files-fixture.php','/var/www/html/config.php',mode,...args,
], { encoding: 'utf8' });
async function parse(res, status = 200) {
  const body = await res.text();
  assert.equal(res.status, status, `${new URL(res.url).pathname} ${body.slice(0, 100)}`);
  assert.match(res.headers.get('cache-control') || '', /no-store/i);
  return JSON.parse(body);
}
const [teacher, coworker, student, outsider] = await Promise.all(['teacher.a', 'teacher.a2', 'student.a', 'teacher.b'].map(user => login(origin, user)));
fixture('seed');
fixture('restore-editor');
const catalog = await parse(await fetch(imports('catalog'), { headers: teacher }));
const proof = [];
for (const filename of ['geometry.txt', 'worksheet.txt']) {
  const file = catalog.files.find(item => item.filename === filename);
  const attached = await fetch(imports('attach'), { method: 'POST', headers: teacher,
    body: new URLSearchParams({ notebook, cmid: file.cmid, fileid: file.fileid, revision: file.revision, sesskey: catalog.sesskey }),
  });
  const { file: linked } = await parse(attached);
  proof.push({ id: linked.id, revision: linked.revision });
}
const record = await parse(await fetch(local('store'), { method: 'POST', headers: { ...teacher, 'content-type': 'application/json', 'x-moodle-plus-secret': secret },
  body: JSON.stringify({ notebook, sesskey: catalog.sesskey, proof, text: outputText,
    definition: { id: 'transformation:exportfixture', title: 'Export test', revision: 'r1', model: '' },
  }),
}), 201);
const route = action => `${origin}/local/aiquizgen/moodleplus_export.php?${new URLSearchParams({ courseid: course, notebook, outputid: record.output.id, action })}`;
const post = (action, headers, body) => fetch(route(action), { method: 'POST', headers, body: new URLSearchParams(body) });
const options = await parse(await fetch(route('options'), { headers: teacher }));
const section = options.sections.find(item => item.visible);
assert.ok(section, 'Native visible section is selectable');
assert.equal(options.activity, null);
for (const session of [coworker, student, outsider]) {
  assert.equal((await fetch(route('options'), { headers: session })).status, 403);
}
assert.equal((await post('stage', teacher, { name, sectionid: 2147483647, sesskey: options.sesskey })).status, 404);
assert.equal((await post('stage', teacher, { name, sectionid: section.id, sesskey: 'invalid' })).status, 403);
const params = { name, sectionid: section.id, sesskey: options.sesskey };
const staged = await parse(await post('stage', teacher, params));
assert.equal(staged.activity.state, 'hidden');
const cmid = staged.activity.id;
const stale = await parse(await post('stage', teacher, params));
assert.equal(stale.activity.id, cmid, 'A stage retry reuses the native File');
const native = () => JSON.parse(fixture('export-state', String(cmid)));
assert.deepEqual(native(), { visible: 0, section: section.id, course: Number(course), hashes: [] });

fixture('restrict-editor');
try {
  assert.equal((await post('release', teacher, { sesskey: options.sesskey })).status, 404);
  assert.equal(native().visible, 0);
  assert.deepEqual(native().hashes, []);
} finally { fixture('restore-editor'); }
assert.equal((await post('release', coworker, { sesskey: options.sesskey })).status, 403);
fixture('deny-release', String(cmid));
try {
  assert.equal((await post('release', teacher, { sesskey: options.sesskey })).status, 403);
  assert.deepEqual(native().hashes, []);
} finally { fixture('allow-release', String(cmid)); }
fixture('show-export', String(cmid));
try {
  assert.equal((await post('release', teacher, { sesskey: options.sesskey })).status, 409);
  assert.deepEqual(native().hashes, []);
} finally { fixture('hide-export', String(cmid)); }

const released = await parse(await post('release', teacher, { sesskey: options.sesskey }));
assert.equal(released.activity.id, cmid);
assert.equal(released.activity.state, 'released');
assert.equal((await parse(await post('release', teacher, { sesskey: options.sesskey }))).activity.id, cmid);
assert.deepEqual(native(), { visible: 1, section: section.id, course: Number(course), hashes: [createHash('sha1').update(outputText).digest('hex')] });
const nativeUrl = new URL(released.activity.url, origin);
assert.equal(nativeUrl.pathname, '/mod/resource/view.php');
const fetched = await fetch(nativeUrl, { headers: student });
assert.equal(fetched.status, 200);
assert.equal(await fetched.text(), outputText);
fixture('hide-export', String(cmid));
try {
  const retried = await parse(await post('release', teacher, { sesskey: options.sesskey }));
  assert.equal(retried.activity.visible, false, 'A release retry honors a later native visibility change');
  assert.equal(native().visible, 0);
} finally { fixture('show-export', String(cmid)); }

console.log('Verified hidden File staging, source-revocation denial, release retry, exact native bytes and student download.');
