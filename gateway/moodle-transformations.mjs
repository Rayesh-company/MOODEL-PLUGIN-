import { OperationError, callMoodle, json, readMoodle, readNotebook, sourceRevision, validateWorkspace, result, checkNotebook } from './moodle-preparation.mjs';
import { mediaManifest } from './moodle-media.mjs';

const maxInput = 8192;
const maxPdfBytes = 12 * 1024 * 1024;
const maxPdfPages = 500;
const maxStreamedPdfBytes = 100 * 1024 * 1024;
const maxTextBytes = 256 * 1024;
const maxPdfManifestBytes = 16 * 1024 * 1024;
const pdfProfiles = new Set(['pdfium-v2', 'pdfium-v3', 'pdfium-v4', 'pdfium-v5', 'pdfium-v6', 'pdfium-v7', 'pdfium-v8', 'pdfium-v9', 'pdfium-v10', 'pdfium-v11']);

export function validateTransformationRequest(value) {
  validateWorkspace(value);
  const { pdfs = [], recordings = [], sources } = value;
  if (typeof value.transformationId !== 'string' || !/^transformation:[a-zA-Z0-9_-]{1,112}$/.test(value.transformationId)
      || !Array.isArray(sources) || sources.length < 1 || sources.length > 8
      || sources.some(id => !Number.isSafeInteger(id) || id < 1)
      || new Set(sources).size !== sources.length
      || !Array.isArray(pdfs) || pdfs.length > sources.length
      || pdfs.some(pdf => !sourceRevision(pdf) || !sources.includes(pdf.id) || !Array.isArray(pdf.pages) || !pdf.pages.length
        || pdf.pages.length > maxPdfPages || pdf.pages.some((page, index) => !Number.isInteger(page) || page < 1
          || page > maxPdfPages || (index > 0 && page <= pdf.pages[index - 1])))
      || !Array.isArray(recordings) || pdfs.length + recordings.length > sources.length
      || recordings.some(item => !sourceRevision(item) || !sources.includes(item.id)
        || typeof item.run !== 'string' || !/^[a-f0-9]{64}$/.test(item.run)
        || (item.wait !== undefined && typeof item.wait !== 'boolean')
        || (item.wait === true ? item.clips !== undefined : (!Array.isArray(item.clips) || !item.clips.length
          || item.clips.length > 30 || item.clips.some((clip, index) => !Number.isInteger(clip) || clip < 0 || clip >= 1800000
            || clip % 60000 !== 0 || (index > 0 && clip <= item.clips[index - 1])))))
      || new Set([...pdfs, ...recordings].map(item => item.id)).size !== pdfs.length + recordings.length) {
    throw new OperationError(400);
  }
  return { ...value, pdfs, recordings };
}

async function preparePdf(dispatch, settings, course, req, signal, notebook, sesskey, { id, revision }) {
  const proof = { id, revision };
  const { manifest, filename } = process.env.MOODLE_PLUS_PDF_STREAM === '1'
    ? await preparePdfStream(dispatch, settings, course, req, signal, { notebook, sesskey, source: proof })
    : await preparePdfLegacy(dispatch, settings, course, req, signal, { notebook, sesskey, source: proof });
  if (!pdfProfiles.has(manifest?.profile) || !Array.isArray(manifest.pages) || manifest.pages.length > maxPdfPages
      || (!manifest.issue && (!manifest.pages.length || manifest.pages.length !== manifest.pageCount))
      || manifest.pages.some((page, index) => page?.number !== index + 1
        || !['readable', 'blank', 'unreadable', 'unprocessed'].includes(page.status)
        || (page.text !== undefined && (typeof page.text !== 'string'
          || !(page.status === 'readable' || (page.status === 'unprocessed' && page.reason === 'ocr-required')))))) {
    throw new OperationError(502);
  }
  return { ...manifest, id, revision, filename };
}

async function preparePdfLegacy(dispatch, settings, course, req, signal, payload) {
  const raw = await readMoodle(dispatch, settings, course, req, signal, 'pdf', payload, 200);
  if (typeof raw?.pdf !== 'string' || typeof raw.filename !== 'string') throw new OperationError(502);
  const content = Buffer.from(raw.pdf, 'base64');
  if (content.length > maxPdfBytes) throw new OperationError(413);
  const manifest = await readNotebook(dispatch, course, '/api/moodle-internal/pdf/prepare',
    signal, content, 39_000, maxPdfManifestBytes);
  return { manifest, filename: raw.filename };
}

async function preparePdfStream(dispatch, settings, course, req, signal, payload) {
  const file = await callMoodle(dispatch, settings, course, req, signal, 'pdfstream', payload, 200,
    'moodleplus_outputs.php', 39_000);
  const length = Number(file.headers['content-length']);
  if (file.headers['content-type'] !== 'application/pdf' || !Number.isSafeInteger(length) || length < 1
      || typeof file.headers['x-moodle-source-filename'] !== 'string') {
    file.destroy();
    throw new OperationError(502);
  }
  if (length > maxStreamedPdfBytes) {
    file.destroy();
    throw new OperationError(413);
  }
  try {
    const filename = decodeURIComponent(file.headers['x-moodle-source-filename']);
    const manifest = await readNotebook(dispatch, course, '/api/moodle-internal/pdf/prepare-stream',
      signal, file, 45_000, maxPdfManifestBytes, { 'content-type': 'application/pdf',
        'content-length': length, 'x-moodle-source-digest': payload.source.revision,
        'x-moodle-pdf-notebook': payload.notebook, 'x-moodle-pdf-source': `file:${payload.source.id}` });
    return { manifest, filename };
  } catch (error) {
    file.destroy();
    throw error;
  }
}

// Match Python splitlines and protect literal source text from becoming a
// location marker in moodle_evidence.segments and check_locations.
const lines = /\r\n|[\n\r\v\f\x1c-\x1e\x85\u2028\u2029]/u;
function literalLines(text) {
  return text.split(lines).map(line => {
    const body = line.trimStart();
    return /^(?:Page|File:|\[|---|\\)/u.test(body) ? '\\' + body : line;
  }).join('\n');
}

export async function prepareManagedInputs(context, request) {
  const { dispatch, settings, course, req, signal } = context;
  const { notebook, sources, pdfs, recordings, sesskey } = request;
  const preparedIds = new Set([...pdfs, ...recordings].map(item => item.id));
  const textIds = sources.filter(id => !preparedIds.has(id));
  const prepared = textIds.length ? await readMoodle(dispatch, settings, course, req, signal, 'prepare', {
    notebook, sources: textIds, sesskey,
  }, 200) : { sources: [] };
  if (!Array.isArray(prepared.sources) || prepared.sources.length !== textIds.length
      || prepared.sources.some((source, i) => !sourceRevision(source) || source.id !== textIds[i]
        || typeof source.text !== 'string' || typeof source.filename !== 'string')) throw new OperationError(502);
  await checkNotebook(dispatch, course, notebook, signal);
  const byId = new Map(prepared.sources.map(source => [source.id, { ...source, text: literalLines(source.text) }]));
  for (const selection of pdfs) {
    const pdf = await preparePdf(dispatch, settings, course, req, signal, notebook, sesskey, selection);
    const pages = selection.pages.map(number => pdf.pages[number - 1]);
    if (pdf.issue || pages.some(page => !page?.text?.trim())) throw new OperationError(422);
    byId.set(pdf.id, {
      id: pdf.id, revision: pdf.revision, filename: pdf.filename, profile: pdf.profile, pages: selection.pages,
      bytes: pages.reduce((total, page) => total + Buffer.byteLength(page.text), 0),
      text: pages.map(page => `Page ${page.number}${page.status === 'unprocessed' ? ' (partial text)' : ''}:\n\n${literalLines(page.text)}`).join('\n\n'),
    });
  }
  for (const { id, revision, run, clips, wait } of recordings) {
    const manifest = await mediaManifest(context, notebook, sesskey, { id, revision });
    if (manifest.run !== run || (wait && manifest.phase !== 'complete')) throw new OperationError(422);
    const selected = wait ? manifest.clips : clips.map(offset => manifest.clips.find(clip => clip.startMs === offset));
    if (selected.some(clip => clip?.state !== 'complete')) throw new OperationError(422);
    const segments = selected.flatMap(clip => clip.segments);
    if (!segments.length) throw new OperationError(422);
    const timestamp = ms => new Date(ms).toISOString().slice(11, 23);
    byId.set(id, {
      id, revision, filename: manifest.filename, profile: manifest.profile, mediaRun: run,
      clips: selected.map(clip => clip.startMs),
      text: segments.map(({ startMs, endMs, language, text }) => `[${timestamp(startMs)}–${timestamp(endMs)}] (${language}) ${text}`).join('\n'),
    });
  }
  const selected = sources.map(id => byId.get(id));
  if (selected.reduce((total, source) => total + (source.bytes ?? Buffer.byteLength(source.text)), 0) > maxTextBytes) {
    throw new OperationError(413);
  }
  const input = selected.map(source => `File: ${source.filename.split(lines).join(" ")}\n\n${source.text}`).join('\n\n---\n\n');
  const proof = selected.map(({ id, revision, profile, pages, mediaRun, clips }) => ({ id, revision, profile, pages, mediaRun, clips }));
  return { input, proof };
}

async function executeTransformation(context, request) {
  const { dispatch, settings, course, req, signal } = context;
  const { notebook, transformationId, sesskey } = request;
  const { input, proof } = await prepareManagedInputs(context, request);
  const path = `/api/transformations/${encodeURIComponent(transformationId)}`;
  const definition = await readNotebook(dispatch, course, path, signal);
  if (!definition || definition.id !== transformationId || typeof definition.updated !== 'string' || !definition.updated
      || typeof definition.title !== 'string' || !definition.title) {
    throw new OperationError(502);
  }
  if (request.definitionRevision && definition.updated !== request.definitionRevision) throw new OperationError(409);
  await readMoodle(dispatch, settings, course, req, signal, 'verify', { notebook, sesskey, proof }, 200);
  const generated = await readNotebook(dispatch, course, '/api/transformations/execute', signal,
    { transformation_id: transformationId, input_text: input });
  if (!generated || generated.transformation_id !== transformationId || typeof generated.output !== 'string'
      || !generated.output.trim() || Buffer.byteLength(generated.output) > 524288
      || (generated.model_id !== null && generated.model_id !== undefined && typeof generated.model_id !== 'string')) {
    throw new OperationError(502);
  }
  const currentDefinition = await readNotebook(dispatch, course, path, signal);
  if (currentDefinition?.id !== transformationId || currentDefinition.updated !== definition.updated) {
    throw new OperationError(409);
  }
  return readMoodle(dispatch, settings, course, req, signal, 'store', {
    notebook, sesskey, proof, text: generated.output,
    definition: { id: transformationId, title: definition.title, revision: definition.updated, model: generated.model_id ?? '' },
  }, 201);
}

export async function runMoodleTransformation(context) {
  const { dispatch, settings, course, req, res, signal, media, previewPdf = false } = context;
  if (!settings.moodleGatewaySecret) {
    result(res, 503);
    return;
  }
  try {
    if (Number(req.headers['content-length'] || 0) > maxInput) {
      req.resume();
      result(res, 413);
      return;
    }
    const request = await json(req, maxInput, 400, 413);
    if (!previewPdf && typeof request?.queued === 'string') {
      return result(res, 200, media.transformationStatus(context, request.queued));
    }
    if (previewPdf) {
      const { notebook, sesskey, source } = validateWorkspace(request);
      if (!sourceRevision(source)) throw new OperationError(400);
      await checkNotebook(dispatch, course, notebook, signal);
      const pdf = await preparePdf(dispatch, settings, course, req, signal, notebook, sesskey, source);
      await readMoodle(dispatch, settings, course, req, signal, 'verify', {
        notebook, sesskey, proof: [{ id: pdf.id, revision: pdf.revision }],
      }, 200);
      result(res, 200, pdf);
      return;
    }
    const selected = validateTransformationRequest(request);
    const waiting = selected.recordings.filter(item => item.wait);
    if (waiting.length) {
      const { notebook, sesskey, transformationId } = selected;
      await checkNotebook(dispatch, course, notebook, signal);
      for (const source of waiting) {
        const manifest = await mediaManifest(context, notebook, sesskey, source);
        if (manifest.run !== source.run) throw new OperationError(422);
      }
      const definition = await readNotebook(dispatch, course, `/api/transformations/${encodeURIComponent(transformationId)}`, signal);
      if (typeof definition?.updated !== 'string') throw new OperationError(502);
      const token = media.queueTransformation(context, async owner => {
        for (const { id, revision } of waiting) {
          const prepared = await media.enqueue(owner, notebook, sesskey, { id, revision });
          if (!prepared) throw new OperationError(422);
        }
        await executeTransformation(owner, { ...selected, definitionRevision: definition.updated });
      });
      result(res, 202, { queued: token });
    } else result(res, 201, await executeTransformation(context, selected));
  } catch (error) {
    result(res, error instanceof OperationError ? error.status : 502);
  }
}
