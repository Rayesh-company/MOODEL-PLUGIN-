const maxUpstream = 4 * 1024 * 1024;
const maxPdfBytes = 12 * 1024 * 1024;

export class OperationError extends Error {
  constructor(status) {
    super(`Moodle operation returned ${status}`);
    this.status = status;
  }
}

export async function json(stream, limit, errorStatus, oversizedStatus = errorStatus) {
  const chunks = [];
  let length = 0;
  for await (const chunk of stream.iterator({ destroyOnReturn: false })) {
    length += chunk.length;
    if (length > limit) {
      if (stream.statusCode === undefined) stream.resume();
      else stream.destroy();
      throw new OperationError(oversizedStatus);
    }
    chunks.push(chunk);
  }
  try {
    return JSON.parse(Buffer.concat(chunks).toString('utf8'));
  } catch {
    throw new OperationError(errorStatus);
  }
}

export function call(dispatch, url, path, headers, payload, signal, timeout) {
  const binary = Buffer.isBuffer(payload);
  const stream = typeof payload?.pipe === 'function';
  const body = binary || stream || payload === undefined ? payload : JSON.stringify(payload);
  return new Promise((resolve, reject) => {
    const outgoing = dispatch(url, {
      path,
      method: body === undefined ? 'GET' : 'POST',
      headers: body === undefined || stream ? headers : {
        ...headers, 'content-type': binary ? 'application/pdf' : 'application/json', 'content-length': Buffer.byteLength(body),
      },
      timeout,
      signal,
    }, resolve);
    outgoing.on('timeout', () => outgoing.destroy());
    outgoing.on('error', error => {
      if (stream) payload.destroy();
      reject(error);
    });
    if (stream) {
      payload.on('error', error => outgoing.destroy(error));
      payload.pipe(outgoing);
    } else outgoing.end(body);
  });
}

export async function callMoodle(dispatch, settings, course, req, signal, action, payload, expected, script = 'moodleplus_outputs.php', timeout = 10_000) {
  const response = await call(dispatch, settings.moodleUpstream,
    `${settings.sitePath}/local/aiquizgen/${script}?courseid=${course.id}&action=${action}`,
    {
      host: settings.moodleUrl.host,
      cookie: req.headers.cookie,
      'x-forwarded-proto': settings.moodleUrl.protocol.slice(0, -1),
      'x-moodle-plus-secret': settings.moodleGatewaySecret,
    }, payload, signal, timeout);
  const expectedStatuses = Array.isArray(expected) ? expected : [expected];
  if (!expectedStatuses.includes(response.statusCode)) {
    response.resume();
    const permitted = [400, 401, 403, 404, 409, 413, 415, 422];
    throw new OperationError(permitted.includes(response.statusCode) ? response.statusCode : 502);
  }
  return response;
}

export async function readMoodle(dispatch, settings, course, req, signal, action, payload, expected) {
  const response = await callMoodle(dispatch, settings, course, req, signal, action, payload, expected);
  return json(response, action === 'pdf' ? Math.ceil(maxPdfBytes / 3) * 4 + 16384 : maxUpstream, 502);
}

export async function readNotebook(dispatch, course, path, signal, payload, timeout = 600_000, maxResponseBytes = maxUpstream, requestHeaders = {}) {
  const response = await call(dispatch, course.api, path,
    { ...requestHeaders, authorization: `Bearer ${course.apiPassword}`, accept: 'application/json' }, payload, signal, timeout);
  if (response.statusCode !== 200) {
    response.resume();
    throw new OperationError([404, 409, 413, 422, 503].includes(response.statusCode) ? response.statusCode : 502);
  }
  return json(response, maxResponseBytes, 502);
}

export function sourceRevision(value) {
  return value && Number.isSafeInteger(value.id) && value.id > 0
    && typeof value.revision === 'string' && /^[a-f0-9]{40}$/.test(value.revision);
}

export function validateWorkspace(value) {
  if (!value || typeof value !== 'object' || typeof value.notebook !== 'string' || !/^notebook:[a-zA-Z0-9_-]{1,112}$/.test(value.notebook)
      || typeof value.sesskey !== 'string' || value.sesskey.length > 128) {
    throw new OperationError(400);
  }
  return value;
}

export function result(res, status, value = {}) {
  if (res.destroyed || res.writableEnded) return;
  res.writeHead(status, { 'cache-control': 'no-store', 'content-type': 'application/json', 'x-content-type-options': 'nosniff' });
  res.end(JSON.stringify(value));
}

export async function checkNotebook(dispatch, course, notebook, signal) {
  const workspace = await readNotebook(dispatch, course, `/api/notebooks/${encodeURIComponent(notebook)}`, signal);
  if (workspace?.id !== notebook) throw new OperationError(404);
}
