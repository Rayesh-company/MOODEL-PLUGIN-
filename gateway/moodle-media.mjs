import { setTimeout as delay } from 'node:timers/promises';
import { createHash, randomUUID } from 'node:crypto';
import {
  OperationError, call, callMoodle, checkNotebook, json, readMoodle, readNotebook, result, sourceRevision, validateWorkspace,
} from './moodle-preparation.mjs';

const internal = '/api/moodle-internal/media';
const maxBytes = 64 * 1024 * 1024;
const maxJobs = 8;

export async function mediaManifest(context, notebook, sesskey, source) {
  const { dispatch, settings, course, req, signal } = context;
  const { filename } = await readMoodle(dispatch, settings, course, req, signal, 'media', { notebook, sesskey, source, inspect: true }, 200);
  const manifest = await readNotebook(dispatch, course, `${internal}/status`, signal, source, 15_000);
  return { ...manifest, filename };
}

async function prepare(context, notebook, sesskey, source) {
  const { dispatch, settings, course, req, signal } = context;
  const verify = () => readMoodle(dispatch, settings, course, req, signal, 'verify', { notebook, sesskey, proof: [source] }, 200);
  const status = await mediaManifest(context, notebook, sesskey, source);
  if (status.phase === 'complete' || !status.run) return;
  const body = await callMoodle(dispatch, settings, course, req, signal, 'media', { notebook, sesskey, source }, 200);
  const length = Number(body.headers['content-length']);
  if (!Number.isSafeInteger(length) || length < 1 || length > maxBytes) {
    body.destroy();
    throw new OperationError(413);
  }
  const endpoint = `${internal}/open/${source.id}/${source.revision}`;
  const uploaded = await call(dispatch, course.api, endpoint, {
    authorization: `Bearer ${course.apiPassword}`, 'content-type': 'application/octet-stream', 'content-length': length,
  }, body, signal, 220_000);
  if (uploaded.statusCode !== 200) {
    uploaded.resume();
    throw new OperationError([409, 413, 503].includes(uploaded.statusCode) ? uploaded.statusCode : 502);
  }
  const opened = await json(uploaded, 4 * 1024 * 1024, 502);
  if (!opened.lease) return;
  const lease = { ...source, lease: opened.lease, run: opened.run };
  try {
    if (opened.run !== status.run) throw new OperationError(409);
    for (const clip of opened.clips) {
      if (clip.state === 'complete') continue;
      for (let attempt = 0; attempt < 2; attempt++) {
        await verify();
        const reply = await readNotebook(dispatch, course, `${internal}/clip`, signal, { ...lease, startMs: clip.startMs }, 60_000);
        if (reply.ok || !reply.retryable) break;
        if (attempt === 0) await delay(800, undefined, { signal });
      }
    }
    await verify();
  } finally {
    await readNotebook(dispatch, course, `${internal}/close`, AbortSignal.timeout(10_000), { ...lease, startMs: 0 }, 10_000).catch(() => {});
  }
}

export function createMediaManager() {
  const jobs = new Map();
  const failed = new Map();
  const transformations = new Map();
  const keyOf = (course, source) => `${course.id}:${source.id}:${source.revision}`;

  function enqueue(context, notebook, sesskey, source) {
    const key = keyOf(context.course, source);
    if (jobs.has(key)) return jobs.get(key).done;
    const courseJobs = [...jobs.values()].filter(job => job.course === context.course.id);
    if (courseJobs.length >= maxJobs) throw new OperationError(503);
    failed.delete(key);
    const job = { course: context.course.id, phase: 'queued' };
    const owner = { ...context, req: { headers: { cookie: context.req.headers.cookie } }, signal: AbortSignal.timeout(75 * 60_000) };
    job.done = Promise.resolve(courseJobs.at(-1)?.done).then(async () => {
      job.phase = 'running';
      await prepare(owner, notebook, sesskey, source);
    }).then(() => true, error => {
      if (failed.size >= 128) failed.delete(failed.keys().next().value);
      failed.set(key, error instanceof OperationError && error.status === 503 ? 'busy' : 'interrupted');
      return false;
    }).finally(() => jobs.delete(key));
    jobs.set(key, job);
    return job.done;
  }

  async function handle(context, start) {
    const { dispatch, settings, course, req, res, signal } = context;
    if (!settings.moodleGatewaySecret) return result(res, 503);
    try {
      const { notebook, sesskey, source } = validateWorkspace(await json(req, 8192, 400, 413));
      if (!sourceRevision(source)) throw new OperationError(400);
      const proof = { id: source.id, revision: source.revision };
      const manifest = await mediaManifest(context, notebook, sesskey, proof);
      const key = keyOf(course, proof);
      if (start && manifest.run && manifest.phase !== 'complete') {
        await checkNotebook(dispatch, course, notebook, signal);
        enqueue(context, notebook, sesskey, proof);
      }
      await readMoodle(dispatch, settings, course, req, signal, 'verify', { notebook, sesskey, proof: [proof] }, 200);
      const job = jobs.get(key);
      if (job) return result(res, start ? 202 : 200, { ...manifest, phase: job.phase, issue: null });
      const issue = manifest.issue || failed.get(key);
      result(res, 200, { ...manifest, issue: issue ?? null, phase: issue && manifest.phase === 'waiting' ? 'failed' : manifest.phase });
    } catch (error) {
      result(res, error instanceof OperationError ? error.status : 502);
    }
  }

  function actor(context) {
    return createHash('sha256').update(`${context.course.id}:${context.req.headers.cookie}`).digest('hex');
  }

  function queueTransformation(context, task) {
    const owner = actor(context);
    const underway = [...transformations.values()].filter(job => job.phase === 'queued');
    if (underway.length >= 32 || underway.filter(job => job.course === context.course.id).length >= maxJobs) {
      throw new OperationError(503);
    }
    if (transformations.size >= 128) {
      const finished = [...transformations].find(([, job]) => job.phase !== 'queued');
      if (finished) transformations.delete(finished[0]);
    }
    const token = randomUUID();
    const job = { owner, course: context.course.id, phase: 'queued' };
    transformations.set(token, job);
    const { dispatch, settings, course } = context;
    const background = { dispatch, settings, course, req: { headers: { cookie: context.req.headers.cookie } }, signal: AbortSignal.timeout(90 * 60_000) };
    void Promise.resolve().then(() => task(background)).then(() => {
      job.phase = 'complete';
    }, error => {
      job.phase = 'failed';
      job.status = error instanceof OperationError ? error.status : 502;
    }).finally(() => setTimeout(() => transformations.delete(token), 15 * 60_000).unref());
    return token;
  }

  function transformationStatus(context, token) {
    const job = transformations.get(token);
    if (!job || job.owner !== actor(context)) throw new OperationError(404);
    return { phase: job.phase, status: job.status };
  }

  return { handle, enqueue, queueTransformation, transformationStatus };
}
