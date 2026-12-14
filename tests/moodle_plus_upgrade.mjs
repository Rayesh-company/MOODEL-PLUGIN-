import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { login } from './fixtures/moodle_login.mjs';

const [origin, beforePath, afterPath] = process.argv.slice(2);
assert.ok(origin && beforePath && afterPath, 'Pass the disposable upgraded Moodle origin and the before and after snapshot files.');
assert.equal(new URL(origin).hostname, '127.0.0.1');
async function snapshot(path) {
  return JSON.parse((await readFile(path, 'utf8')).replace(/^\uFEFF/, ''));
}

const [before, after] = await Promise.all([snapshot(beforePath), snapshot(afterPath)]);
assert.ok(after.version > before.version);
assert.deepEqual(after.records, before.records, 'Legacy Quiz, question, attempt, grade, settings, and permissions retain their records');
const { course, link, attempt, cmid } = after.records;
assert.equal(after.records.courseSetting, String(course));
assert.equal(after.records.limit, '17');
const [teacher, coworker, student, administrator] = await Promise.all(
  ['teacher.a', 'teacher.a2', 'student.a', 'admin'].map(name => login(origin, name)),
);

async function status(path, headers, expected) {
  const response = await fetch(new URL(path, origin), { headers, redirect: 'manual' });
  assert.equal(response.status, expected, path);
  return response;
}

const endpoint = `/local/aiquizgen/moodleplus_access.php?courseid=${course}`;
await status(`${endpoint}&scope=course`, teacher, 204);
await status(`${endpoint}&scope=course`, coworker, 403);
await status(`${endpoint}&scope=course`, student, 403);
await status(`${endpoint}&scope=administration`, administrator, 204);
const launch = await status(`/local/aiquizgen/moodleplus.php?id=${course}`, teacher, 303);
assert.equal(new URL(launch.headers.get('location'), origin).pathname, `/moodle-plus/courses/${course}/notebooks`);
await status(link, student, 200);
const review = `/mod/quiz/review.php?attempt=${attempt.id}&cmid=${cmid}`;
await status(review, teacher, 200);
const restricted = await status(review, student, 303);
assert.equal(new URL(restricted.headers.get('location'), origin).href, link, 'Legacy student review settings are still enforced');
console.log(`Moodle upgrade ${before.version} to ${after.version} preserved the native quiz link, finished attempt, grade, generation tracking, course settings and role override.`);
