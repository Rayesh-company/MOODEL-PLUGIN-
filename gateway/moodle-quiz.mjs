import { createHash } from 'node:crypto';
import { quizWording } from '../study/quiz_wording.js';
import { OperationError, callMoodle, checkNotebook, json, readMoodle, readNotebook, result, validateWorkspace } from './moodle-preparation.mjs';
import { prepareManagedInputs, validateTransformationRequest } from './moodle-transformations.mjs';

const maxText = 256 * 1024;
const maxBody = 1024 * 1024;
const typeNames = new Set(['multichoice', 'truefalse', 'shortanswer', 'essay', 'match', 'ordering']);
const sourceId = /^source:[a-zA-Z0-9_-]{1,112}$/;
const transformationId = /^transformation:[a-zA-Z0-9_-]{1,112}$/;
const keys = /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/;

async function quizMoodle(context, action, payload) {
  const { dispatch, settings, course, req, signal } = context;
  const publishing = action === 'stage' || action === 'publish';
  const response = await callMoodle(dispatch, settings, course, req, signal, action, payload,
    publishing ? [200, 409] : 200, 'moodleplus_quiz.php', 90_000);
  if (response.statusCode === 409) {
    const body = await json(response, maxBody, 409);
    const error = new OperationError(409);
    if (body?.errorcode === 'quizgradevisibility') error.errorcode = body.errorcode;
    throw error;
  }
  return json(response, maxBody, 502);
}

function publicationActivity(receipt, settings) {
  const activity = receipt?.activity;
  if (receipt?.status !== 200 || receipt.error || receipt.errorcode || !Number.isSafeInteger(activity?.id) || activity.id < 1
      || typeof activity.released !== 'boolean' || typeof activity.visible !== 'boolean'
      || typeof activity.name !== 'string' || activity.name.trim() === ''
      || activity.url !== new URL(`${settings.sitePath}/mod/quiz/view.php?id=${activity.id}`, settings.moodleUrl).href) {
    throw new OperationError(502);
  }
  return activity;
}

async function notebookSource(context, notebook, id) {
  const { dispatch, course, signal } = context;
  if (!sourceId.test(id)) throw new OperationError(400);
  const source = await readNotebook(dispatch, course, `/api/moodle-internal/quiz/source/${encodeURIComponent(id)}?${new URLSearchParams({ notebook })}`, signal);
  if (source?.id !== id || typeof source.full_text !== 'string' || !source.full_text.trim()) {
    throw new OperationError(404);
  }
  const title = source.title || 'Notebook source';
  const identity = [title, source.full_text];
  if (source.pdfRevision) identity.push(source.pdfRevision);
  const revision = createHash('sha256').update(JSON.stringify(identity)).digest('hex');
  return { id, title, revision, text: source.full_text };
}

async function verifyNotebookSources(context, notebook, sources) {
  for (const source of sources) {
    try {
      const current = await notebookSource(context, notebook, source.id);
      if (source.revision !== current.revision) throw new OperationError(404);
    } catch (error) {
      if (error instanceof OperationError && error.status === 413) throw new OperationError(404);
      throw error;
    }
  }
}

async function verify(context, workspace, proof) {
  const { dispatch, settings, course, req, signal } = context;
  if (proof.moodle.length) {
    await readMoodle(dispatch, settings, course, req, signal, 'verify', { ...workspace, proof: proof.moodle }, 200);
  }
  await verifyNotebookSources(context, workspace.notebook, proof.notebook);
}

const same = (left, right) => JSON.stringify(left) === JSON.stringify(right);

function parseSetup(workspace, value) {
  const { selection, options, profileId, profileRevision } = value;
  if (typeof profileId !== 'string' || !transformationId.test(profileId) || typeof profileRevision !== 'string' || !profileRevision
      || profileRevision.length > 128 || !selection || !options || !Number.isInteger(options.count) || options.count < 1 || options.count > 20
      || !Array.isArray(options.types) || !options.types.length || new Set(options.types).size !== options.types.length
      || options.types.length > options.count || options.types.some(type => !typeNames.has(type))
      || !['fa', 'en'].includes(options.language) || !['easy', 'standard', 'analytical'].includes(options.difficulty)
      || typeof options.objective !== 'string' || options.objective.length > 2000
      || typeof options.instructions !== 'string' || options.instructions.length > 8000) throw new OperationError(400);
  const { notebookSources = [], sources = [], pdfs = [], recordings = [] } = selection;
  if (!Array.isArray(notebookSources) || notebookSources.some(id => typeof id !== 'string' || !sourceId.test(id))
      || new Set(notebookSources).size !== notebookSources.length || !Array.isArray(sources) || !Array.isArray(pdfs) || !Array.isArray(recordings)
      || sources.length + notebookSources.length > 8 || sources.length + notebookSources.length < 1
      || recordings.some(item => item?.wait) || (!sources.length && (pdfs.length || recordings.length))) throw new OperationError(400);
  if (sources.length) validateTransformationRequest({ ...workspace, sources, pdfs, recordings, transformationId: profileId });
  return { selection: { sources, pdfs, recordings, notebookSources }, options, profileId, profileRevision };
}

async function prepare(context, workspace, setup) {
  const { dispatch, course, signal } = context;
  const { selection } = setup;
  await checkNotebook(dispatch, course, workspace.notebook, signal);
  const managed = selection.sources.length
    ? await prepareManagedInputs(context, { ...selection, ...workspace }) : { input: '', proof: [] };
  const direct = await Promise.all(selection.notebookSources.map(id => notebookSource(context, workspace.notebook, id)));
  const inputText = [managed.input, ...direct.map(source => `Source: ${source.title}\n\n${source.text}`)].filter(Boolean).join('\n\n---\n\n');
  if (!inputText.trim()) throw new OperationError(422);
  if (Buffer.byteLength(inputText) > maxText) throw new OperationError(413);
  const proof = { moodle: managed.proof, notebook: direct.map(({ id, title, revision }) => ({ id, title, revision })) };
  return { inputText, proof };
}

function parseQuestions(text, options) {
  if (typeof text !== 'string' || Buffer.byteLength(text) > 524288) throw new OperationError(422);
  let questions;
  try {
    questions = JSON.parse(text.trim().replace(/^```(?:json)?\s*\r?\n/i, '').replace(/\r?\n```$/, '')).questions;
  } catch {
    throw new OperationError(422);
  }
  const types = new Set(Array.isArray(questions) ? questions.map(item => item?.qtype) : []);
  if (questions?.length !== options.count || types.size !== options.types.length || options.types.some(type => !types.has(type))) {
    throw new OperationError(422);
  }
  for (const question of questions) {
    question.questiontext = quizWording(question.questiontext);
    if (question.generalfeedback) question.generalfeedback = quizWording(question.generalfeedback);
  }
  return questions;
}

function publicDraft(draft) {
  const { snapshot, selection, ...publicFields } = draft;
  return { ...publicFields, ...(snapshot && { profile: { id: snapshot.id, title: snapshot.title, revision: snapshot.revision } }) };
}

async function generateDraft(context, workspace, key, setup) {
  const { dispatch, course, signal } = context;
  let existing;
  try {
    existing = (await quizMoodle(context, 'find', { ...workspace, key })).draft;
  } catch (error) {
    if (!(error instanceof OperationError) || error.status !== 404) throw error;
  }
  if (existing) {
    if (!same(existing.selection, setup.selection) || !same(existing.options, setup.options)
        || existing.snapshot.id !== setup.profileId || existing.snapshot.revision !== setup.profileRevision) throw new OperationError(409);
    await verifyNotebookSources(context, workspace.notebook, existing.proof.notebook);
    return publicDraft(existing);
  }
  const { inputText, proof } = await prepare(context, workspace, setup);
  await verify(context, workspace, proof);
  const output = await readNotebook(dispatch, course, '/api/moodle-internal/quiz/execute', signal,
    { profileId: setup.profileId, revision: setup.profileRevision, inputText, options: setup.options });
  const questions = parseQuestions(output.text, setup.options);
  await verify(context, workspace, proof);
  const { draft } = await quizMoodle(context, 'create', { ...workspace, key, proof, selection: setup.selection,
    options: setup.options, snapshot: output.snapshot, questions });
  return publicDraft(draft);
}

export function createQuizQueue() {
  const jobs = new Map();
  const location = (context, workspace, key) => `${context.course.id}/${workspace.notebook}/${key}`;
  const actor = context => createHash('sha256').update(context.req.headers.cookie || '').digest('hex');

  function start(context, workspace, key, setup) {
    const identity = location(context, workspace, key);
    const current = jobs.get(identity);
    const signature = createHash('sha256').update(JSON.stringify(setup)).digest('hex');
    if (current?.phase === 'running') {
      if (current.actor !== actor(context) || current.signature !== signature) throw new OperationError(409);
      return { phase: 'running' };
    }
    if ([...jobs.values()].filter(job => job.course === context.course.id && job.phase === 'running').length >= 5) {
      throw new OperationError(503);
    }
    if (jobs.size >= 100) {
      const expired = [...jobs].find(([, job]) => job.phase !== 'running');
      if (expired) jobs.delete(expired[0]);
      else throw new OperationError(503);
    }
    const job = { phase: 'running', course: context.course.id, actor: actor(context), signature };
    jobs.set(identity, job);
    const { dispatch, settings, course } = context;
    const owner = { dispatch, settings, course, req: { headers: { cookie: context.req.headers.cookie } }, signal: AbortSignal.timeout(600_000) };
    void generateDraft(owner, workspace, key, setup).then(() => {
      job.phase = 'complete';
    }, error => {
      job.phase = 'failed';
      job.status = error instanceof OperationError ? error.status : 502;
    }).finally(() => setTimeout(() => {
      if (jobs.get(identity) === job) jobs.delete(identity);
    }, 10 * 60_000).unref());
    return { phase: 'running' };
  }

  async function status(context, workspace, key) {
    const job = jobs.get(location(context, workspace, key));
    if (job?.actor === actor(context)) {
      if (job.phase === 'running') return { phase: 'running' };
      if (job.phase === 'failed') throw new OperationError(job.status);
    }
    const { draft } = await quizMoodle(context, 'find', { ...workspace, key });
    await verifyNotebookSources(context, workspace.notebook, draft.proof.notebook);
    return { phase: 'complete', draft: publicDraft(draft) };
  }
  return { start, status };
}

export async function handleMoodleQuiz(context, action) {
  const { dispatch, settings, course, req, res, signal } = context;
  if (!settings.moodleGatewaySecret) return result(res, 503);
  try {
    const value = validateWorkspace(await json(req, maxBody, 400, 413));
    const workspace = { notebook: value.notebook, sesskey: value.sesskey };
    if (action === 'list') {
      const { drafts } = await quizMoodle(context, 'list', workspace);
      const visible = [];
      for (const draft of drafts) {
        try {
          await verifyNotebookSources(context, workspace.notebook, draft.proof.notebook);
          visible.push(publicDraft(draft));
        } catch (error) {
          if (!(error instanceof OperationError) || error.status !== 404) throw error;
        }
      }
      return result(res, 200, { drafts: visible });
    }
    if (action === 'generate') {
      if (typeof value.key !== 'string' || !keys.test(value.key)) throw new OperationError(400);
      const setup = parseSetup(workspace, value);
      if (value.background === true) {
        return result(res, 202, context.queue.start(context, workspace, value.key, setup));
      }
      return result(res, 200, { draft: await generateDraft(context, workspace, value.key, setup) });
    }
    if (action === 'status') {
      if (typeof value.key !== 'string' || !keys.test(value.key)) throw new OperationError(400);
      return result(res, 200, await context.queue.status(context, workspace, value.key));
    }
    if (!Number.isSafeInteger(value.id) || value.id < 1) throw new OperationError(400);
    const where = { ...workspace, id: value.id };
    const { draft } = await quizMoodle(context, 'read', where);
    await verifyNotebookSources(context, workspace.notebook, draft.proof.notebook);
    if (action === 'read') return result(res, 200, { draft: publicDraft(draft) });
    if (action === 'options') return result(res, 200, await quizMoodle(context, 'options', where));
    if (!Number.isSafeInteger(value.revision) || value.revision !== draft.revision) throw new OperationError(409);
    const target = { ...where, revision: value.revision };
    if (action === 'publish') {
      const publication = { ...target, settings: value.settings };
      const staged = await quizMoodle(context, 'stage', publication);
      const stage = publicationActivity(staged, settings);
      if (stage.released) {
        if (stage.visible !== value.settings.visible) throw new OperationError(409);
        return result(res, 200, staged);
      }
      if (stage.visible) throw new OperationError(409);
      await verifyNotebookSources(context, workspace.notebook, draft.proof.notebook);
      const receipt = await quizMoodle(context, 'publish', publication);
      const activity = publicationActivity(receipt, settings);
      if (!activity.released || activity.id !== stage.id || activity.visible !== value.settings.visible) {
        throw new OperationError(502);
      }
      return result(res, 200, receipt);
    }
    if (action === 'approve') {
      const updated = await quizMoodle(context, 'approve', target);
      return result(res, 200, { draft: publicDraft(updated.draft) });
    }
    let questions = value.questions;
    if (action === 'regenerate') {
      if (draft.cmid || !Number.isSafeInteger(value.index) || !draft.questions[value.index]) throw new OperationError(409);
      const previous = draft.questions[value.index];
      const options = { ...draft.options, count: 1, types: [previous.qtype] };
      const { inputText, proof } = await prepare(context, workspace, { selection: draft.selection });
      if (!same(proof, draft.proof)) throw new OperationError(404);
      await verify(context, workspace, proof);
      const output = await readNotebook(dispatch, course, '/api/moodle-internal/quiz/execute', signal, {
        profileId: draft.snapshot.id, revision: draft.snapshot.revision, options, inputText, snapshot: draft.snapshot,
        previousQuestion: previous.questiontext,
      });
      questions = [...draft.questions];
      [questions[value.index]] = parseQuestions(output.text, options);
      await verify(context, workspace, proof);
    }
    if (!Array.isArray(questions) || questions.some(item => !draft.options.types.includes(item?.qtype))) throw new OperationError(422);
    const updated = await quizMoodle(context, 'edit', { ...target, questions });
    result(res, 200, { draft: publicDraft(updated.draft) });
  } catch (error) {
    result(res, error instanceof OperationError ? error.status : 502,
      error instanceof OperationError && error.errorcode === 'quizgradevisibility' ? { errorcode: error.errorcode } : {});
  }
}
