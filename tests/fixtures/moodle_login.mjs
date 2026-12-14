import assert from 'node:assert/strict';

export async function login(origin, username) {
  const page = await fetch(`${origin}/login/index.php`, { redirect: 'manual' });
  const cookie = (page.headers.get('set-cookie') || '').split(';')[0];
  const token = (await page.text()).match(/name="logintoken"\s+value="([^"]+)"/)?.[1];
  assert.ok(cookie && token, `Moodle session and form token for ${username}`);
  const passwordVariable = username === 'admin' ? 'MOODLE_FIXTURE_ADMIN_PASSWORD' : 'MOODLE_FIXTURE_USER_PASSWORD';
  const password = process.env[passwordVariable];
  assert.ok(password, `Set ${passwordVariable} for the local Moodle fixture`);
  const response = await fetch(`${origin}/login/index.php`, {
    method: 'POST', redirect: 'manual', headers: { cookie, origin },
    body: new URLSearchParams({ username, password, logintoken: token }),
  });
  const location = response.headers.get('location');
  assert.match(location || '', /testsession=/, `Successful Moodle login for ${username}`);
  const session = (response.headers.get('set-cookie') || '').split(';')[0] || cookie;
  const verified = await fetch(location, { redirect: 'manual', headers: { cookie: session } });
  assert.equal(verified.status, 303, `Moodle session confirmed for ${username}`);
  return { cookie: (verified.headers.get('set-cookie') || '').split(';')[0] || session };
}
