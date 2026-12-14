import assert from 'node:assert/strict';
import { login } from './fixtures/moodle_login.mjs';

// Expects the disposable Moodle fixture accounts described in the launch plan.
const [origin, courseA, courseB, phase = 'enabled'] = process.argv.slice(2);
assert.ok(origin && courseA && courseB, 'Pass the Moodle origin and the two fixture course IDs.');
const launch = `/local/aiquizgen/moodleplus.php?id=${courseA}`;
const authorize = (course, scope = 'course') => `/local/aiquizgen/moodleplus_access.php?courseid=${course}&scope=${scope}`;


const teacher = await login(origin, 'teacher.a');
async function probe(path, headers, expected, method = 'GET') {
  const response = await fetch(`${origin}${path}`, { redirect: 'manual', headers, method });
  assert.equal(response.status, expected, `${method} ${path}`);
  assert.match(response.headers.get('cache-control') || '', /no-store/i);
  assert.equal(await response.text(), '', 'The auth endpoint returns no identity or session data');
}

const allowed = phase === 'disabled' ? 403 : 204;
await probe(authorize(courseA), teacher, allowed);
const navigation = await fetch(`${origin}/course/view.php?id=${courseA}`, { headers: teacher });
const coursePage = await navigation.text();
const legacy = `/local/aiquizgen/view.php?id=${courseA}`;
assert.ok(coursePage.includes(phase === 'disabled' ? legacy : launch), 'Correct course navigation entry');
const entry = await fetch(`${origin}${launch}`, { headers: teacher, redirect: 'manual' });
if (phase === 'disabled') {
  assert.equal(entry.status, 404, 'Disabled launch fails closed');
  console.log('Disabled Moodle Plus preserves the legacy course entry.');
  process.exit(0);
}
assert.equal(entry.status, 303, 'Course entry redirects on the Moodle origin');
assert.equal(new URL(entry.headers.get('location'), origin).href, `${origin}/moodle-plus/courses/${courseA}/notebooks`);
assert.ok(!coursePage.includes(legacy), 'Enabled course has one plugin entry');

const [coTeacher, student, otherTeacher, administrator] = await Promise.all(
  ['teacher.a2', 'student.a', 'teacher.b', 'admin'].map(username => login(origin, username)),
);
await probe(authorize(courseA), coTeacher, phase === 'revoked' ? 403 : 204);
await probe(authorize(courseA), student, 403);
const studentPage = await fetch(`${origin}/course/view.php?id=${courseA}`, { headers: student });
assert.ok(!(await studentPage.text()).includes(launch), 'Student course navigation stays free of the teacher entry');
await probe(authorize(courseA), otherTeacher, 403);
const otherCourse = await fetch(`${origin}/course/view.php?id=${courseB}`, { headers: otherTeacher });
const otherPage = await otherCourse.text();
const otherLaunch = `/local/aiquizgen/moodleplus.php?id=${courseB}`;
assert.ok(otherPage.includes(phase === 'both' ? otherLaunch : `/local/aiquizgen/view.php?id=${courseB}`),
  'Other course navigation follows its own enablement');
if (phase === 'both') {
  const settings = await fetch(`${origin}/admin/settings.php?section=local_aiquizgen`, { headers: administrator });
  const settingsPage = await settings.text();
  assert.ok(settingsPage.includes(`/moodle-plus/courses/${courseA}/settings/models`));
  assert.ok(settingsPage.includes(`/moodle-plus/courses/${courseB}/settings/models`));
  await probe(authorize(courseB), otherTeacher, 204);
  await probe(authorize(courseB, 'administration'), administrator, 204);
  const otherEntry = await fetch(`${origin}${otherLaunch}`, { headers: otherTeacher, redirect: 'manual' });
  assert.equal(new URL(otherEntry.headers.get('location'), origin).href, `${origin}/moodle-plus/courses/${courseB}/notebooks`);
} else {
  await probe(authorize(courseB, 'administration'), administrator, 403);
}
await probe(authorize(courseB), teacher, 403);
await probe(authorize(courseA), administrator, 403);
await probe(authorize(courseA, 'administration'), administrator, 204);
await probe(authorize(courseA, 'administration'), teacher, 403);
await probe(authorize(courseA, 'anything'), administrator, 403);
await probe(authorize(courseA), {}, 401);
await probe(authorize(courseA), teacher, 405, 'POST');
const studentEntry = await fetch(`${origin}${launch}`, { headers: student, redirect: 'manual' });
assert.equal(studentEntry.status, 403, 'Direct launch respects course authorization');
console.log(`Moodle Plus HTTP authorization passed (${phase}).`);
