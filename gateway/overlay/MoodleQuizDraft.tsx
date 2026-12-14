'use client'

import { useId, useState } from 'react'
import { getWorkspaceLanguage } from '@/lib/locales'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'
import { moodleCourseId, moodleFilesUrl, moodlePrefix } from '@/lib/moodle'
import { moodleQuizLabels, quizSelect, type QuizType } from '@/components/sources/MoodleQuizFields'

export interface Question {
  qtype: QuizType
  questiontext: string
  generalfeedback: string
  answers?: { text: string; iscorrect: boolean }[]
  correctanswer?: boolean
  acceptedanswers?: string[]
  rubric?: string
  pairs?: { question: string; answer: string }[]
  items?: string[]
}

interface DraftSummary {
  id: number
  title: string
  revision: number
  approved: number
  cmid: number
  released: boolean
}

export interface QuizDraft extends DraftSummary {
  questions: Question[]
  profile: { id: string; title: string; revision: string }
  options: { objective: string; instructions: string }
  proof: {
    moodle: { id: number; revision: string; pages?: number[]; clips?: number[] }[]
    notebook: { id: string; title: string; revision: string }[]
  }
}

const draftKey = (notebook: string, id: number) => ['moodle-quiz-draft', moodlePrefix, notebook, id]
export const quizDraftsKey = (notebook: string) => ['moodle-quiz-drafts', moodlePrefix, notebook]

class QuizError extends Error {
  constructor(readonly status: number, readonly code?: string) { super(`Moodle Quiz returned ${status}`) }
}

export async function quizRequest<T>(action: string, body: object): Promise<T> {
  const response = await fetch(`${moodlePrefix}/api/moodle/quiz/${action}`, {
    method: 'POST', cache: 'no-store', headers: { 'content-type': 'application/json' }, body: JSON.stringify(body),
  })
  if (!response.ok) {
    const body = response.status === 409 ? await response.json().catch(() => null) : null
    throw new QuizError(response.status, body?.errorcode)
  }
  return response.json()
}

export function quizError(error: unknown, text: ReturnType<typeof moodleQuizLabels>) {
  if (error instanceof QuizError) {
    if (error.code === 'quizgradevisibility') return text.gradeVisibilityFailed
    if ([401, 403, 404].includes(error.status)) return text.unavailable
    if (error.status === 409) return text.stale
    if ([400, 413, 415, 422].includes(error.status)) return text.invalidResult
  }
  return text.failed
}

export function useQuizSession(notebook: string, sesskey?: string) {
  const query = useQuery({
    queryKey: ['moodle-quiz-session', moodlePrefix, notebook],
    enabled: !!notebook && !sesskey,
    queryFn: async () => {
      const response = await fetch(`${moodleFilesUrl}?${new URLSearchParams({ courseid: moodleCourseId, action: 'list', notebook })}`, { cache: 'no-store' })
      if (!response.ok) throw new QuizError(response.status)
      return response.json() as Promise<{ sesskey: string }>
    },
    retry: false,
  })
  return sesskey || query.data?.sesskey
}

const duration = (ms: number) => new Date(ms).toISOString().slice(11, 19)
type Text = ReturnType<typeof moodleQuizLabels>

function EditList({ values, minimum, onChange, render, empty, text }: {
  values: number[]; minimum: number; onChange: (index: number) => void; render: (index: number) => React.ReactNode;
  empty: () => void; text: Text
}) {
  return <div className="space-y-2">
    {values.map(index => <div key={index} className="flex items-end gap-2">
      <div className="min-w-0 flex-1">{render(index)}</div>
      <Button type="button" variant="ghost" size="sm" disabled={values.length <= minimum} onClick={() => onChange(index)}>{text.remove}</Button>
    </div>)}
    <Button type="button" variant="outline" size="sm" disabled={values.length >= 8} onClick={empty}>{text.add}</Button>
  </div>
}

function QuestionEditor({ initial, text, disabled, save, cancel }: {
  initial: Question; text: Text; disabled: boolean; save: (question: Question) => void; cancel: () => void
}) {
  const [question, setQuestion] = useState(initial)
  const update = (patch: Partial<Question>) => setQuestion(value => ({ ...value, ...patch }))
  return <form className="space-y-3" onSubmit={event => { event.preventDefault(); save(question) }}>
    <label className="grid gap-1 text-sm">{text.question}
      <Textarea aria-label={text.question} required maxLength={4000} dir="auto" value={question.questiontext} onChange={event => update({ questiontext: event.target.value })} />
    </label>
    {question.answers && <EditList values={question.answers.map((_, index) => index)} minimum={2} text={text}
      onChange={index => update({ answers: question.answers?.filter((_, item) => item !== index) })}
      empty={() => update({ answers: [...question.answers!, { text: '', iscorrect: false }] })}
      render={index => <div className="space-y-1">
        <label className="grid gap-1 text-sm">{text.answer} {index + 1}
          <Input required maxLength={500} dir="auto" value={question.answers![index].text}
            onChange={event => update({ answers: question.answers?.map((value, item) => item === index ? { ...value, text: event.target.value } : value) })} />
        </label>
        <label className="flex items-center gap-2 text-sm"><input type="radio" name="correct-answer" required checked={question.answers![index].iscorrect}
          onChange={() => update({ answers: question.answers?.map((value, item) => ({ ...value, iscorrect: item === index })) })} />{text.correct}</label>
      </div>} />}
    {question.qtype === 'truefalse' && <label className="grid gap-1 text-sm">{text.answer}
      <select aria-label={text.answer} className={quizSelect} value={String(question.correctanswer)} onChange={event => update({ correctanswer: event.target.value === 'true' })}>
        <option value="true">{text.true}</option><option value="false">{text.false}</option>
      </select>
    </label>}
    {question.qtype === 'essay' && <label className="grid gap-1 text-sm">{text.rubric}
      <Textarea required maxLength={4000} dir="auto" value={question.rubric} onChange={event => update({ rubric: event.target.value })} />
    </label>}
    {question.pairs && <EditList values={question.pairs.map((_, index) => index)} minimum={3} text={text}
      onChange={index => update({ pairs: question.pairs?.filter((_, item) => item !== index) })}
      empty={() => update({ pairs: [...question.pairs!, { question: '', answer: '' }] })}
      render={index => <div className="grid grid-cols-2 gap-2">{(['question', 'answer'] as const).map(field => <label key={field} className="grid gap-1 text-sm">
        {field === 'question' ? text.matchPrompt : text.answer} {index + 1}
        <Input required maxLength={500} dir="auto" value={question.pairs![index][field]}
          onChange={event => update({ pairs: question.pairs?.map((value, item) => item === index ? { ...value, [field]: event.target.value } : value) })} />
      </label>)}</div>} />}
    {(['acceptedanswers', 'items'] as const).map(field => {
      const values = question[field]
      return values && <EditList key={field} values={values.map((_, index) => index)} minimum={field === 'items' ? 3 : 1} text={text}
        onChange={index => update({ [field]: values.filter((_, item) => item !== index) })}
        empty={() => update({ [field]: [...values, ''] })}
        render={index => <label className="grid gap-1 text-sm">{field === 'items' ? text.order : text.answer} {index + 1}
          <Input required maxLength={500} dir="auto" value={values[index]}
            onChange={event => update({ [field]: values.map((value, item) => index === item ? event.target.value : value) })} />
        </label>} />
    })}
    <label className="grid gap-1 text-sm">{text.feedback}
      <Textarea maxLength={2000} dir="auto" value={question.generalfeedback} onChange={event => update({ generalfeedback: event.target.value })} />
    </label>
    <div className="flex flex-wrap gap-2"><Button size="sm" disabled={disabled}>{text.save}</Button>
      <Button type="button" size="sm" variant="outline" disabled={disabled} onClick={cancel}>{text.cancel}</Button></div>
  </form>
}

function QuestionPreview({ question, text }: { question: Question; text: Text }) {
  return <div className="space-y-2 text-sm">
    <p dir="auto" className="whitespace-pre-wrap font-medium">{question.questiontext}</p>
    {question.answers && <ul className="space-y-1.5">{question.answers.map((item, index) => <li key={index} dir="auto"
      className={item.iscorrect ? "rounded-lg border-s-4 border-teal-600 bg-teal-500/10 px-3 py-2 font-medium" : "rounded-lg bg-muted/50 px-4 py-2"}>{item.text}{item.iscorrect && ` · ${text.correct}`}</li>)}</ul>}
    {question.qtype === 'truefalse' && <p>{question.correctanswer ? text.true : text.false}</p>}
    {question.rubric && <p dir="auto" className="whitespace-pre-wrap">{question.rubric}</p>}
    {question.pairs && <ul className="list-disc space-y-1 ps-5">{question.pairs.map((pair, index) => <li key={index} dir="auto">{pair.question} · {pair.answer}</li>)}</ul>}
    {(question.items || question.acceptedanswers) && <ol className="list-decimal space-y-1 ps-5">
      {(question.items || question.acceptedanswers)?.map((item, index) => <li key={index} dir="auto">{item}</li>)}
    </ol>}
    {question.generalfeedback && <p dir="auto" className="whitespace-pre-wrap text-muted-foreground">{question.generalfeedback}</p>}
  </div>
}

interface PublicationSettings {
  title: string; section: number; category: number; group: number; visible: boolean; mode: 'practice' | 'graded';
  minutes: number; attempts: number; feedback: 'after' | 'hidden'; open: number; close: number
}
interface Activity { id: number; url: string; name: string; released: boolean; visible: boolean }
interface Destinations {
  settings: PublicationSettings | null; activity: Activity | null; groups: { id: number; name: string }[];
  sections: { id: number; name: string; visible: boolean }[]; categories: { id: number; name: string; bank: string }[]
  gradeissue?: boolean
  earlysolutions?: boolean
}

function localDate(seconds: number) {
  if (!seconds) return ''
  const value = new Date(seconds * 1000)
  return new Date(value.getTime() - value.getTimezoneOffset() * 60000).toISOString().slice(0, 16)
}

function PublishQuiz({ draft, destinations, workspace, text, onPublished, onGradeBlocked }: {
  draft: QuizDraft; destinations: Destinations; workspace: { notebook: string; sesskey: string }; text: Text;
  onPublished: () => void; onGradeBlocked: () => void
}) {
  const [settings, setSettings] = useState<PublicationSettings>(destinations.settings ?? {
    title: draft.title, section: 0, category: 0, group: 0, visible: true, mode: 'practice',
    minutes: 0, attempts: 1, feedback: 'after', open: 0, close: 0,
  })
  const update = (patch: Partial<PublicationSettings>) => setSettings(value => ({ ...value, ...patch }))
  const publish = useMutation({
    mutationFn: () => quizRequest<{ activity: Activity }>('publish', { ...workspace, id: draft.id, revision: draft.revision, settings }),
    onSuccess: onPublished,
    onError: (error) => {
      if (error instanceof QuizError && error.code === 'quizgradevisibility') onGradeBlocked()
    },
  })
  const activity = publish.data?.activity ?? destinations.activity
  const gradeBlocked = publish.error instanceof QuizError && publish.error.code === 'quizgradevisibility'
  if (activity?.released) return <div className="space-y-2"><p role="status">{text.published}</p>
    {destinations.gradeissue && <p role="alert" className="text-sm">{text.existingGradeVisibility}</p>}
    <Button asChild size="sm"><a href={activity.url}>{text.openMoodle}</a></Button></div>
  return <details className="space-y-3 rounded-md border p-3">
    <summary className="cursor-pointer text-sm font-medium">{text.publish}</summary>
    <form className="space-y-3" onSubmit={event => { event.preventDefault(); publish.mutate() }}>
      <fieldset disabled={!!destinations.settings || publish.isPending} className="grid gap-3 sm:grid-cols-2">
        <label className="grid gap-1 text-sm sm:col-span-2">{text.title}
          <Input required maxLength={255} dir="auto" value={settings.title} onChange={event => update({ title: event.target.value })} />
        </label>
        <label className="grid gap-1 text-sm">{text.section}
          <select aria-label={text.section} required className={quizSelect} value={settings.section || ''} onChange={event => update({ section: Number(event.target.value) })}>
            <option value="">{text.chooseDestination}</option>
            {destinations.sections.map(section => <option key={section.id} disabled={settings.visible && !section.visible} value={section.id}>{section.name}</option>)}
          </select>
        </label>
        <label className="grid gap-1 text-sm">{text.category}
          <select aria-label={text.category} required className={quizSelect} value={settings.category || ''} onChange={event => update({ category: Number(event.target.value) })}>
            <option value="">{text.chooseDestination}</option>
            {destinations.categories.map(category => <option key={category.id} value={category.id}>{category.bank} · {category.name}</option>)}
          </select>
        </label>
        {!!destinations.groups.length && <label className="grid gap-1 text-sm">{text.audience}
          <select aria-label={text.audience} className={quizSelect} value={settings.group} onChange={event => update({ group: Number(event.target.value) })}>
            <option value={0}>{text.course}</option>{destinations.groups.map(group => <option key={group.id} value={group.id}>{group.name}</option>)}
          </select>
        </label>}
        <label className="grid gap-1 text-sm">{text.mode}
          <select aria-label={text.mode} className={quizSelect} value={settings.mode} onChange={event => update({ mode: event.target.value as PublicationSettings['mode'] })}>
            <option value="practice">{text.practice}</option><option value="graded">{text.graded}</option>
          </select>
        </label>
        <label className="grid gap-1 text-sm">{text.minutes}
          <Input type="number" min={0} max={300} value={settings.minutes} onChange={event => update({ minutes: Number(event.target.value) })} />
        </label>
        <label className="grid gap-1 text-sm">{text.attempts}
          <Input type="number" min={0} max={10} value={settings.attempts} onChange={event => update({ attempts: Number(event.target.value) })} />
        </label>
        <p className="text-xs text-muted-foreground sm:col-span-2">{text.durationHelp}</p>
        {(['open', 'close'] as const).map(field => <label key={field} className="grid gap-1 text-sm">{field === 'open' ? text.opens : text.closes}
          <Input type="datetime-local" dir="ltr" value={localDate(settings[field])}
            onChange={event => update({ [field]: event.target.value ? Math.floor(new Date(event.target.value).getTime() / 1000) : 0 })} />
        </label>)}
        {settings.mode === 'graded' && <p className="text-sm sm:col-span-2">{text.marksAfterSubmission}</p>}
        <label className="grid gap-1 text-sm">{settings.mode === 'graded' ? text.solutionRelease : text.feedback}
          <select className={quizSelect} value={settings.feedback} onChange={event => update({ feedback: event.target.value as PublicationSettings['feedback'] })}>
            <option value="after">{settings.mode === 'graded'
              ? (destinations.earlysolutions ? text.afterAttemptsOrClose : text.afterClose) : text.after}</option>
            <option value="hidden">{text.hiddenFeedback}</option>
          </select>
        </label>
        <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={settings.visible}
          onChange={event => update({ visible: event.target.checked })} />{text.show}</label>
      </fieldset>
      {!destinations.categories.length && <p role="status" className="text-sm">{text.requiresBank}</p>}
      {publish.isError && <p role="alert" className="text-sm text-destructive">{quizError(publish.error, text)}</p>}
      {gradeBlocked && activity && <Button asChild size="sm" variant="outline"><a href={activity.url}>{text.openMoodle}</a></Button>}
      <Button size="sm" disabled={publish.isPending || !settings.section || !settings.category || !settings.title.trim()}>
        {publish.isPending ? text.loading : gradeBlocked ? text.retryPublication : text.publish}
      </Button>
    </form>
  </details>
}

export function MoodleQuizDraft({ id, notebook, sesskey, initial, language }: {
  id: number; notebook: string; sesskey: string; initial?: QuizDraft; language?: string
}) {
  const text = moodleQuizLabels(language)
  const workspace = { notebook, sesskey }
  const client = useQueryClient()
  const [index, setIndex] = useState<number | null>(null)
  const prefix = useId()
  const locale = getWorkspaceLanguage(language)
  const queryKey = draftKey(notebook, id)
  const query = useQuery({ queryKey, initialData: initial, retry: false, gcTime: 0, refetchInterval: 5000,
    queryFn: async () => (await quizRequest<{ draft: QuizDraft }>('read', { ...workspace, id })).draft })
  const draft = query.data
  const approved = !!draft && draft.approved === draft.revision
  const optionsKey = ['moodle-quiz-destinations', moodlePrefix, notebook, id, draft?.revision, draft?.cmid]
  const destinations = useQuery({ queryKey: optionsKey, enabled: approved, retry: false,
    queryFn: () => quizRequest<Destinations>('options', { ...workspace, id }) })
  const edit = useMutation({
    mutationFn: (change: { action: string; questions?: Question[]; index?: number }) =>
      quizRequest<{ draft: QuizDraft }>(change.action, { ...workspace, id, revision: draft?.revision, questions: change.questions, index: change.index }),
    onSuccess: ({ draft }) => {
      client.setQueryData(queryKey, draft)
      void client.invalidateQueries({ queryKey: quizDraftsKey(notebook) })
      setIndex(null)
    },
  })
  if (query.isError) return <p role="alert" className="text-sm text-destructive">{quizError(query.error, text)}</p>
  if (!draft) return <p role="status" className="text-sm">{text.loading}</p>
  return <section className="min-w-0 space-y-4 [overflow-wrap:anywhere]" aria-label={text.draft}>
    <div className="space-y-1">
      <h3 tabIndex={-1} data-quiz-draft-heading className="text-lg font-semibold leading-8" dir="auto">{draft.title}</h3>
      <p className="text-sm text-muted-foreground">{text.profile} · <bdi>{draft.profile.title}</bdi></p>
      {draft.options.objective && <p dir="auto" className="text-sm">{draft.options.objective}</p>}
      {draft.options.instructions && <details className="text-sm"><summary>{text.instructions}</summary><p dir="auto">{draft.options.instructions}</p></details>}
      {draft.proof.moodle.map(source => <p key={source.id} className="text-xs text-muted-foreground" dir="auto">
        {source.pages ? `PDF · ${source.pages.join(', ')}` : source.clips ? source.clips.map(duration).join(', ') : ''}
      </p>)}
      {draft.proof.notebook.map(source => <p key={source.id} className="text-xs text-muted-foreground" dir="auto">{source.title}</p>)}
    </div>
    {draft.questions.length > 1 && <nav aria-label={text.draft} className="flex flex-wrap gap-1.5 border-y py-3">
      {draft.questions.map((question, item) => <button key={item} type="button"
        aria-label={text.question + ' ' + (item + 1).toLocaleString(locale) + ' · ' + text.names[question.qtype]}
        aria-current={index === item ? 'step' : undefined}
        className="min-h-10 min-w-10 rounded-lg bg-muted px-2 text-sm font-medium hover:bg-primary/10 focus-visible:ring-2 focus-visible:ring-primary aria-current:bg-primary aria-current:text-primary-foreground"
        onClick={() => {
          const target = document.getElementById(prefix + item)
          target?.focus({ preventScroll: true })
          target?.scrollIntoView({ block: 'start' })
        }}>{(item + 1).toLocaleString(locale)}</button>)}
    </nav>}
    <ol className="space-y-3">
      {draft.questions.map((question, item) => <li id={prefix + item} tabIndex={-1}
        className="scroll-mt-14 space-y-3 rounded-xl border bg-background p-4 leading-7 focus:ring-2 focus:ring-primary" key={item}>
        <p className="text-sm font-semibold text-primary">{text.question} {(item + 1).toLocaleString(locale)} · {text.names[question.qtype]}</p>
        {index === item ? <QuestionEditor initial={question} text={text} disabled={edit.isPending} cancel={() => setIndex(null)}
          save={value => edit.mutate({ action: 'edit', questions: draft.questions.map((question, i) => i === item ? value : question) })} /> : <>
          <QuestionPreview question={question} text={text} />
          {!draft.cmid && <div className="flex flex-wrap gap-1">
            <Button size="sm" variant="ghost" disabled={edit.isPending || index !== null} onClick={() => setIndex(item)}>{text.edit}</Button>
            <Button size="sm" variant="ghost" disabled={edit.isPending || index !== null} onClick={() => edit.mutate({ action: 'regenerate', index: item })}>{text.regenerate}</Button>
            <Button size="sm" variant="ghost" disabled={edit.isPending || index !== null || draft.questions.length === 1}
              onClick={() => edit.mutate({ action: 'edit', questions: draft.questions.filter((_, i) => i !== item) })}>{text.remove}</Button>
          </div>}
        </>}
      </li>)}
    </ol>
    {edit.isPending && <p role="status" className="text-sm">{text.loading}</p>}
    {edit.isError && <p role="alert" className="text-sm text-destructive">{quizError(edit.error, text)}</p>}
    {!approved && <Button size="sm" disabled={edit.isPending || index !== null} onClick={() => edit.mutate({ action: 'approve' })}>{text.approve}</Button>}
    {approved && <p role="status" className="text-sm">{text.approved}</p>}
    {approved && destinations.isPending && <p role="status" className="text-sm">{text.loading}</p>}
    {approved && destinations.isError && <div role="alert" className="space-y-2 text-sm">
      <p className="text-destructive">{quizError(destinations.error, text)}</p>
      <Button type="button" variant="outline" size="sm" onClick={() => void destinations.refetch()}>{text.retryPublication}</Button>
    </div>}
    {approved && index === null && destinations.isSuccess && <PublishQuiz draft={draft} key={`${draft.id}:${draft.revision}`} text={text}
      destinations={destinations.data} workspace={workspace}
      onGradeBlocked={() => { void client.invalidateQueries({ queryKey: optionsKey }) }}
      onPublished={() => {
        void client.invalidateQueries({ queryKey })
        void client.invalidateQueries({ queryKey: quizDraftsKey(notebook) })
        void client.invalidateQueries({ queryKey: optionsKey })
      }} />}
  </section>
}

export function MoodleQuizDrafts({ notebook, sesskey, language }: { notebook: string; sesskey?: string; language?: string }) {
  const [active, setActive] = useState<number | null>(null)
  const text = moodleQuizLabels(language)
  const session = useQuizSession(notebook, sesskey)
  const drafts = useQuery({ queryKey: quizDraftsKey(notebook), enabled: !!session, retry: false, refetchInterval: 10000,
    queryFn: () => quizRequest<{ drafts: DraftSummary[] }>('list', { notebook, sesskey: session }) })
  if ((!drafts.isSuccess || !drafts.data.drafts.length) && !active) return null
  return <section className="mb-3 space-y-1" aria-label={text.drafts}>
    <h3 className="text-xs font-medium text-muted-foreground">{text.drafts}</h3>
    {drafts.data?.drafts.map(draft => <Button key={draft.id} variant="ghost" size="sm" className="max-w-full justify-start"
      onClick={() => setActive(draft.id)}><bdi className="truncate">{draft.title}</bdi></Button>)}
    <Dialog open={active !== null} onOpenChange={open => { if (!open) setActive(null) }}>
      <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-2xl">
        <DialogHeader><DialogTitle>{text.draft}</DialogTitle><DialogDescription className="sr-only">{text.drafts}</DialogDescription></DialogHeader>
        {active && session && <MoodleQuizDraft id={active} notebook={notebook} sesskey={session} language={language} />}
      </DialogContent>
    </Dialog>
  </section>
}
