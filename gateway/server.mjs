import { readFile } from 'node:fs/promises';
import { timingSafeEqual } from 'node:crypto';
import { createServer, request as httpRequest } from 'node:http';
import { request as httpsRequest } from 'node:https';
import { pathToFileURL } from 'node:url';
import { classify } from './routes.mjs';
import { runMoodleTransformation } from './moodle-transformations.mjs';
import { createMediaManager } from './moodle-media.mjs';
import { createQuizQueue, handleMoodleQuiz } from './moodle-quiz.mjs';

const readMethods = ['GET', 'HEAD'];
const requestHeaders = [
  'accept', 'accept-language', 'content-type', 'content-length', 'range', 'if-range',
  'rsc', 'next-router-state-tree', 'next-router-prefetch', 'next-router-segment-prefetch', 'next-url',
];
const nextDevelopmentHeaders = ['x-nextjs-html-request-id', 'x-nextjs-request-id', 'next-hmr-refresh'];
const responseHeaders = [
  'content-type', 'content-length', 'content-encoding', 'content-disposition', 'content-range', 'accept-ranges', 'vary',
];

function url(value, label, allowPath = false) {
  const parsed = new URL(value);
  if (!['http:', 'https:'].includes(parsed.protocol) || parsed.username || parsed.password || parsed.search || parsed.hash
      || (!allowPath && parsed.pathname !== '/')) {
    throw new Error(`${label} must have an HTTP or HTTPS address${allowPath ? '' : ' without a path'}.`);
  }
  return parsed;
}

function configure(config) {
  const moodleUrl = url(config.moodleUrl, 'Moodle URL', true);
  const moodleUpstream = url(config.moodleUpstream, 'Moodle upstream');
  const sitePath = moodleUrl.pathname.replace(/\/$/, '');
  const base = `${sitePath}/moodle-plus`;
  const courses = new Map();
  const upstreams = new Set([moodleUpstream.origin]);
  if (!Array.isArray(config.courses) || !config.courses.length) throw new Error('Configure at least one course.');
  for (const course of config.courses) {
    if (!Number.isSafeInteger(course.id) || course.id < 1 || courses.has(course.id)) {
      throw new Error('Each course must have a unique positive integer ID.');
    }
    const frontend = url(course.frontend, 'Frontend upstream');
    const api = url(course.api, 'API upstream');
    if (frontend.origin === api.origin || upstreams.has(frontend.origin) || upstreams.has(api.origin)) {
      throw new Error('Each course must have unique frontend and API upstreams.');
    }
    if (typeof course.apiPassword !== 'string' || !/^[\x21-\x7e]{16,}$/.test(course.apiPassword)) {
      throw new Error(`Configure a private API password for course ${course.id}.`);
    }
    upstreams.add(frontend.origin);
    upstreams.add(api.origin);
    courses.set(course.id, { ...course, frontend, api, prefix: `${base}/courses/${course.id}` });
  }
  if (config.legacyCourseId !== undefined && !courses.has(config.legacyCourseId)) {
    throw new Error('The previous workspace must refer to a configured course.');
  }
  const moodleGatewaySecret = config.moodleGatewaySecret ?? process.env.MOODLE_PLUS_MOODLE_SECRET ?? '';
  if (moodleGatewaySecret && (typeof moodleGatewaySecret !== 'string' || !/^[\x21-\x7e]{32,}$/.test(moodleGatewaySecret))) {
    throw new Error('The private Moodle gateway secret must contain at least 32 printable characters.');
  }
  return { moodleUrl, moodleUpstream, moodleGatewaySecret, sitePath, base, courses, legacyCourseId: config.legacyCourseId };
}

function parsePath(target) {
  const queryIndex = target.indexOf('?');
  const raw = queryIndex < 0 ? target : target.slice(0, queryIndex);
  const query = queryIndex < 0 ? '' : target.slice(queryIndex);
  if (!raw.startsWith('/') || raw.includes('//') || /[\s#\\]/.test(target)) return null;
  try {
    const segments = raw.split('/').map(decodeURIComponent);
    if (segments.some(segment => segment === '.' || segment === '..' || /[\x00-\x1f\x7f/\\%?#;]/.test(segment))) return null;
    return { raw, query, decoded: segments.join('/') };
  } catch {
    return null;
  }
}

function send(res, status, headers = {}, body = '') {
  res.writeHead(status, { 'cache-control': 'no-store', 'x-content-type-options': 'nosniff', ...headers });
  res.end(body);
}

function request(url, options, onResponse) {
  const dispatch = url.protocol === 'https:' ? httpsRequest : httpRequest;
  return dispatch(url, options, onResponse);
}

function probe(settings, cookie, id, scope, signal) {
  const { moodleUrl, moodleUpstream, sitePath } = settings;
  if (!cookie) return Promise.resolve(401);
  return new Promise(resolve => {
    const auth = request(moodleUpstream, {
      path: `${sitePath}/local/aiquizgen/moodleplus_access.php?courseid=${id}&scope=${scope}`,
      headers: { host: moodleUrl.host, cookie, 'x-forwarded-proto': moodleUrl.protocol.slice(0, -1) }, signal,
      timeout: 5000,
    }, upstream => {
      upstream.resume();
      resolve([204, 401, 403].includes(upstream.statusCode) ? upstream.statusCode : 502);
    });
    auth.on('timeout', () => auth.destroy());
    auth.on('error', () => resolve(502));
    auth.end();
  });
}

function copyHeaders(headers, names) {
  return Object.fromEntries(names.filter(name => headers[name] !== undefined).map(name => [name, headers[name]]));
}

function forward({ req, res, upstream, path, course, publicUrl, signal, isApi, privatePdf = false }) {
  const headers = copyHeaders(req.headers, privatePdf ? [...requestHeaders,
    'x-moodle-source-digest', 'x-moodle-pdf-notebook', 'x-moodle-pdf-source'] : requestHeaders);
  if (isApi) {
    headers.authorization = `Bearer ${course.apiPassword}`;
  } else {
    // Next.js pairs its streamed navigation response with the WebSocket using these IDs.
    Object.assign(headers, copyHeaders(req.headers, nextDevelopmentHeaders));
    headers.host = publicUrl.host;
    headers['x-forwarded-proto'] = publicUrl.protocol.slice(0, -1);
  }
  const outgoing = request(upstream, { method: req.method, path, headers, signal, timeout: 600_000 }, response => {
    const responseFields = copyHeaders(response.headers, responseHeaders);
    if (response.headers.location) {
      let location;
      try {
        location = new URL(response.headers.location, `${publicUrl.origin}${isApi ? course.prefix : ''}${path}`);
      } catch {
        response.resume();
        send(res, 502);
        return;
      }
      if (location.origin !== publicUrl.origin || !location.pathname.startsWith(`${course.prefix}/`)) {
        response.resume();
        send(res, 502);
        return;
      }
      responseFields.location = location.pathname + location.search + location.hash;
    }
    if (response.headers['content-type']?.startsWith('text/event-stream')) responseFields['x-accel-buffering'] = 'no';
    res.writeHead(response.statusCode, { ...responseFields, 'cache-control': 'no-store', 'x-content-type-options': 'nosniff' });
    response.on('error', () => res.destroy());
    response.pipe(res);
  });
  outgoing.on('timeout', () => outgoing.destroy());
  outgoing.on('error', () => {
    if (res.destroyed || res.writableEnded) return;
    if (res.headersSent) res.destroy();
    else send(res, 502);
  });
  req.on('error', () => outgoing.destroy());
  req.pipe(outgoing);
}

export function createGateway(config) {
  const settings = configure(config);
  const media = createMediaManager();
  const quizQueue = createQuizQueue();
  const { moodleUrl, sitePath, base, courses, legacyCourseId } = settings;
  return createServer(async (req, res) => {
    const controller = new AbortController();
    res.on('close', () => controller.abort());
    // Private Moodle-to-course transport. Never accept a browser session as authority here.
    const internal = req.url.match(/^\/moodle-plus\/internal\/assistant\/([1-9]\d*)\/(catalog|ask|pdf-status|pdf-prepare)$/);
    if (internal) {
      const course = courses.get(Number(internal[1]));
      const token = Buffer.from(req.headers['x-moodle-plus-secret'] ?? '');
      const key = Buffer.from(settings.moodleGatewaySecret);
      if (!course || req.method !== 'POST' || !key.length || token.length !== key.length ||
          !timingSafeEqual(token, key) || req.headers.origin || req.headers.cookie) return send(res, 403);
      const privatePdf = internal[2] === 'pdf-prepare';
      return forward({ req, res, upstream: course.api, course, publicUrl: moodleUrl, isApi: true, privatePdf,
        path: privatePdf ? '/api/moodle-internal/pdf/prepare-stream?assistant_only=1'
          : '/api/moodle-internal/assistant/' + internal[2], signal: controller.signal });
    }
    if (req.headers.host !== moodleUrl.host) return send(res, 400);
    const parsed = parsePath(req.url);
    if (!parsed) return send(res, 400);
    const { raw, decoded, query } = parsed;
    if (!raw.startsWith(`${base}/`)) return send(res, 404);

    const match = raw.slice(base.length).match(/^\/courses\/([1-9][0-9]*)(\/.*)?$/);
    const legacy = !match && legacyCourseId !== undefined && readMethods.includes(req.method);
    const course = courses.get(match ? Number(match[1]) : legacy ? legacyCourseId : null);
    if (!course) return send(res, 404);
    const path = (legacy ? decoded.slice(base.length) : decoded.slice(course.prefix.length)) || '/';
    const route = classify(path, req.method);
    if (!route || (legacy && !route.document)) return send(res, 404);
    if (!readMethods.includes(req.method) && req.headers.origin !== moodleUrl.origin) return send(res, 403);

    const authorize = scope => probe(settings, req.headers.cookie, course.id, scope, controller.signal);
    const authorizeRoute = async () => {
      if (route.scope !== 'shared') return authorize(route.scope);
      const courseAccess = await authorize('course');
      return courseAccess === 403 ? authorize('administration') : courseAccess;
    };
    let status;
    let canOperate = false;
    let canManage = false;
    if (route.target === 'config') {
      const [operate, manage] = await Promise.all([authorize('course'), authorize('administration')]);
      canOperate = operate === 204;
      canManage = manage === 204;
      status = canOperate || canManage ? 204 : operate === 401 && manage === 401 ? 401 : [operate, manage].includes(502) ? 502 : 403;
    } else {
      status = await authorizeRoute();
    }
    if (res.destroyed) return;
    if (status !== 204) {
      if (status === 401 && route.document && req.headers['sec-fetch-dest'] === 'document') {
        return send(res, 303, { location: `${sitePath}/login/index.php` });
      }
      return send(res, status);
    }
    if (legacy || !match?.[2]) {
      const destination = legacy && path !== '/' ? raw.slice(base.length) : '/notebooks';
      return send(res, 303, { location: `${course.prefix}${destination}${query}` });
    }
    if (route.target === 'config' || route.target === 'auth') {
      const body = route.target === 'auth' ? { auth_enabled: false } : {
        apiUrl: `${moodleUrl.origin}${course.prefix}`,
        courseUrl: `${sitePath}/course/view.php?id=${course.id}`,
        loginUrl: `${sitePath}/login/index.php`, canOperate, canManage,
      };
      return send(res, 200, { 'content-type': 'application/json' }, JSON.stringify(body));
    }
    if (route.target === 'moodle-transformation' || route.target === 'moodle-pdf') {
      await runMoodleTransformation({ dispatch: request, settings, course, req, res, signal: controller.signal, media, previewPdf: route.target === 'moodle-pdf' });
      return;
    }
    if (route.target === 'moodle-media') {
      await media.handle({ dispatch: request, settings, course, req, res, signal: controller.signal }, path.endsWith('/prepare'));
      return;
    }
    if (route.target === 'moodle-quiz') {
      await handleMoodleQuiz({ dispatch: request, settings, course, req, res, signal: controller.signal, queue: quizQueue }, path.split('/').at(-1));
      return;
    }
    const isApi = route.target === 'api';
    if (isApi) {
      let timer;
      const scheduleCheck = () => {
        timer = setTimeout(async () => {
          const currentAccess = await authorizeRoute();
          if (res.destroyed || res.writableEnded) return;
          if (currentAccess === 204) scheduleCheck();
          else if (res.headersSent) res.destroy();
          else send(res, currentAccess);
        }, 5000);
      };
      res.on('close', () => clearTimeout(timer));
      scheduleCheck();
    }
    forward({ req, res, upstream: isApi ? course.api : course.frontend,
      path: (isApi ? raw.slice(course.prefix.length) : raw) + query, course, publicUrl: moodleUrl,
      signal: controller.signal, isApi });
  });
}

if (process.argv[1] && pathToFileURL(process.argv[1]).href === import.meta.url) {
  const file = process.env.MOODLE_PLUS_CONFIG;
  if (!file) throw new Error('Set MOODLE_PLUS_CONFIG to the private gateway configuration file.');
  const config = JSON.parse(await readFile(file, 'utf8'));
  const courses = config.courses.map(course => ({ ...course, apiPassword: process.env[course.apiPasswordEnv] }));
  const port = Number(process.env.MOODLE_PLUS_PORT ?? 18890);
  const host = process.env.MOODLE_PLUS_HOST ?? '127.0.0.1';
  createGateway({ ...config, courses }).listen(port, host, () => process.stdout.write(`Moodle Plus gateway listening on ${host}:${port}\n`));
}
