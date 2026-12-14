import assert from 'node:assert/strict';
import { Readable, Writable } from 'node:stream';
import test from 'node:test';
import { handleMoodleQuiz } from '../gateway/moodle-quiz.mjs';

const origin = new URL('http://fixture.test/school');
function receipt(released, visible, id = 58) {
  return { status: 200, activity: { id, name: 'سنجش', released, visible,
    url: new URL(`/school/mod/quiz/view.php?id=${id}`, origin).href } };
}

async function publish(stage, final, visible = true) {
  const body = { notebook: 'notebook:fixture', sesskey: 'fixture', id: 11, revision: 3, settings: { visible } };
  const req = Readable.from([Buffer.from(JSON.stringify(body))]);
  req.headers = {};
  const res = { writeHead(status) { this.status = status; }, end(data) { this.body = JSON.parse(data); } };
  const calls = [];
  function dispatch(url, options, done) {
    const action = new URL(options.path, origin).searchParams.get('action');
    const responses = { read: { draft: { revision: 3, proof: { notebook: [] } } }, stage, publish: final };
    calls.push(action);
    return new Writable({ write(chunk, encoding, callback) { callback(); }, final(callback) {
      const response = Readable.from([Buffer.from(JSON.stringify(responses[action]))]);
      response.statusCode = responses[action]?.status === 409 ? 409 : 200;
      done(response);
      callback();
    } });
  }
  await handleMoodleQuiz({ req, res, dispatch, course: { id: 2 },
    settings: { moodleUrl: origin, sitePath: '/school', moodleGatewaySecret: 'fixture' } }, 'publish');
  return { ...res, calls };
}

test('rejects invalid publication receipts at the stage and final boundaries', async () => {
  const staged = receipt(false, false);
  const released = receipt(true, true);
  const badUrl = { ...released, activity: { ...released.activity, url: 'http://fixture.test/' } };
  for (const invalid of [{ errorcode: 'dmlwriteexception' }, { ...released, errorcode: 'dmlwriteexception' },
    {}, badUrl, receipt(true, true, 0)]) {
    const first = await publish(invalid, released);
    assert.equal(first.status, 502);
    assert.deepEqual(first.calls, ['read', 'stage']);
    assert.equal((await publish(staged, invalid)).status, 502);
  }
  for (const invalid of [staged, receipt(true, true, 59), receipt(true, false)]) {
    assert.equal((await publish(staged, invalid)).status, 502);
  }
});

test('preserves the grade visibility retry error without exposing upstream details', async () => {
  const mismatch = { status: 409, errorcode: 'quizgradevisibility', detail: 'private' };
  for (const result of [await publish(mismatch, {}), await publish(receipt(false, false), mismatch)]) {
    assert.equal(result.status, 409);
    assert.deepEqual(result.body, { errorcode: 'quizgradevisibility' });
  }
  assert.deepEqual((await publish({ status: 409, errorcode: 'other' }, {})).body, {});
});

test('accepts verified visible and hidden releases and reuses an existing release', async () => {
  assert.equal((await publish(receipt(true, false), {}, true)).status, 409);
  for (const visible of [true, false]) {
    const final = receipt(true, visible);
    const result = await publish(receipt(false, false), final, visible);
    assert.equal(result.status, 200);
    assert.deepEqual(result.body, final);
    const repeated = await publish(final, {}, visible);
    assert.equal(repeated.status, 200);
    assert.deepEqual(repeated.calls, ['read', 'stage']);
  }
});
