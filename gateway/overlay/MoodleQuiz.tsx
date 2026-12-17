'use client'

import { useRef, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { ChevronDown } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Textarea } from '@/components/ui/textarea'
import { transformationsApi } from '@/lib/api/transformations'
import { useNotebooks } from '@/lib/hooks/use-notebooks'
import { moodlePrefix } from '@/lib/moodle'
import type { LinkedCourseFile } from '@/components/sources/MoodleFiles'
import { MoodleQuizDraft, quizDraftsKey, quizError, quizRequest, useQuizSession, type QuizDraft } from '@/components/sources/MoodleQuizDraft'
import { MoodleMediaPreparation, isMoodleMedia, mediaBytesLimit, type MediaSelection } from '@/components/sources/MoodleMediaPreparation'
import { MoodlePdfPreparation, pdfBytesLimit, type PdfSelection } from '@/components/sources/MoodlePdfPreparation'
import { moodleQuizLabels, QuizDefaultsFields, quizSelect, type QuizOptions } from '@/components/sources/MoodleQuizFields'

export const quizTransformation = 'moodle-plus-quiz'

interface QuizRun {
  notebook: string
  sesskey: string
  key: string
  profileId: string
  profileRevision: string
  options: QuizOptions
  selection: { sources: number[]; pdfs: PdfSelection[]; recordings: MediaSelection[]; notebookSources: string[] }
}

export function eligibleQuizFile(file: LinkedCourseFile) {
  return (file.mimetype === 'text/plain' && file.bytes <= 262144) ||
    (file.mimetype === 'application/pdf' && file.bytes <= pdfBytesLimit) ||
    (isMoodleMedia(file.mimetype) && file.bytes <= mediaBytesLimit)
}

export type QuizSource = { id: string; title: string | null; status?: string }

export function MoodleQuiz({ sources = [], sourceReadyForQuiz = true, notebook, associated, sourceId, sourceTitle, files, initialFile, language, sesskey }: {
  sources?: QuizSource[]; sourceReadyForQuiz?: boolean;
  notebook?: string; associated?: string[]; sourceId?: string; sourceTitle?: string; files?: LinkedCourseFile[];
  initialFile?: number; language?: string; sesskey?: string
}) {
  const [selectedBook, setBook] = useState('')
  const book = notebook || (associated?.includes(selectedBook) ? selectedBook : associated?.[0]) || ''
  const [direct, setDirect] = useState<string[]>([])
  const notebookSources = sourceId ? [sourceId] : direct
  const unavailable = direct.some(id => !sources.some(item => item.id === id && (!item.status || item.status === 'completed')))
  const { data: notebooks = [] } = useNotebooks(false, !notebook && (associated?.length ?? 0) > 1)
  const session = useQuizSession(book, sesskey)
  const text = moodleQuizLabels(language)
  const client = useQueryClient()
  const [selectedId, setSelectedId] = useState('')
  const [customOptions, setOptions] = useState<QuizOptions | null>(null)
  const [selected, setSelected] = useState<number[]>(initialFile ? [initialFile] : [])
  const [pdfs, setPdfs] = useState<Record<number, PdfSelection>>({})
  const [media, setMedia] = useState<Record<number, MediaSelection | undefined>>({})
  const [expanded, setExpanded] = useState(true)
  const [draft, setDraft] = useState<QuizDraft | null>(null)
  const [error, setError] = useState('')
  const last = useRef<{ signature: string; key: string } | null>(null)
  const review = useRef<HTMLDivElement>(null)
  const definitions = useQuery({ queryKey: ['moodle-quiz-profiles', moodlePrefix], queryFn: transformationsApi.list, retry: false })
  const profiles = definitions.data?.filter(item => item.quiz_profile?.enabled) ?? []
  const definition = profiles.find(item => item.id === selectedId) ?? (profiles.length === 1 ? profiles[0] : undefined)
  const profile = definition?.quiz_profile
  const options = customOptions ?? (profile ? { count: profile.count, types: profile.types, language: profile.language,
    difficulty: profile.difficulty, objective: '', instructions: '' } : null)
  const chosen = (files ?? []).filter(file => selected.includes(file.id) && eligibleQuizFile(file) && file.notebook === book)
  const selectedPdfs = chosen.filter(file => file.mimetype === 'application/pdf')
  const selectedMedia = chosen.filter(file => isMoodleMedia(file.mimetype))
  const measuredPages = selectedPdfs.flatMap(file => pdfs[file.id]?.revision === file.revision && pdfs[file.id]?.pages.length ? [pdfs[file.id]] : [])
  const measuredClips = selectedMedia.flatMap(file => {
    const selection = media[file.id]
    return selection?.revision === file.revision && selection.clips?.length ? [selection] : []
  })
  const eligible = (files ?? []).filter(file => file.notebook === book && eligibleQuizFile(file))
  const sourceReady = !!book && sourceReadyForQuiz && !unavailable && (notebookSources.length + chosen.length > 0)
    && notebookSources.length + chosen.length <= 8 && chosen.length === selected.length && measuredPages.length === selectedPdfs.length
    && measuredClips.length === selectedMedia.length
  const generation = useMutation({
    mutationFn: async (body: QuizRun) => {
      await quizRequest('generate', { ...body, background: true })
      for (let attempt = 0; attempt < 300; attempt++) {
        const status = await quizRequest<{ phase: string; draft?: QuizDraft }>('status', { notebook: body.notebook, sesskey: body.sesskey, key: body.key })
        if (status.draft) return { draft: status.draft }
        await new Promise(resolve => setTimeout(resolve, 2000))
      }
      throw new Error('Quiz generation did not finish in time')
    },
    onSuccess: ({ draft }) => {
      setDraft(draft)
      setExpanded(false)
      if (profile) setOptions({ count: profile.count, types: profile.types, difficulty: profile.difficulty,
        language: profile.language, objective: '', instructions: '' })
      last.current = null
      void client.invalidateQueries({ queryKey: quizDraftsKey(book) })
      requestAnimationFrame(() => review.current?.querySelector<HTMLElement>('[data-quiz-draft-heading]')?.focus())
    },
    onError: () => { void definitions.refetch() },
  })
  function chooseProfile(id: string) {
    setSelectedId(id)
    const defaults = profiles.find(item => item.id === id)?.quiz_profile
    if (defaults) setOptions({ count: defaults.count, types: defaults.types, language: defaults.language,
      difficulty: defaults.difficulty, objective: options?.objective ?? '', instructions: options?.instructions ?? '' })
    else setOptions(null)
    setError('')
    generation.reset()
  }
  function generate() {
    if (!profile || !definition || !options || !session || !sourceReady) return
    if (!options.types.length || options.count < options.types.length || options.count > profile.maximum) {
      setError(text.invalid)
      return
    }
    setError('')
    const body = { notebook: book, sesskey: session, profileId: definition.id, profileRevision: definition.updated, options,
      selection: { sources: chosen.map(file => file.id), pdfs: measuredPages, recordings: measuredClips, notebookSources } }
    const signature = JSON.stringify(body)
    if (last.current?.signature !== signature) last.current = { signature, key: crypto.randomUUID() }
    generation.mutate({ ...body, key: last.current.key })
  }
  return <section data-moodle-quiz className="space-y-4 rounded-md border bg-background p-3 sm:p-4" aria-label={text.generator}>
    <Button type="button" size="sm" variant="ghost" className="w-full justify-between px-0" aria-expanded={expanded}
      onClick={() => setExpanded(value => !value)}>{text.settings}<ChevronDown className={`size-4 ${expanded ? 'rotate-180' : ''}`} aria-hidden /></Button>
    {expanded && <form className="space-y-3" onSubmit={event => { event.preventDefault(); generate() }}>
      <fieldset disabled={generation.isPending} className="space-y-3">
        {sourceTitle && <p className="text-sm text-muted-foreground">{text.source} · <bdi>{sourceTitle}</bdi></p>}
        {!notebook && (associated?.length ?? 0) > 1 && <label className="grid gap-1 text-sm">{text.notebook}
          <select aria-label={text.notebook} className={quizSelect} value={book} onChange={event => { setBook(event.target.value); setDraft(null) }}>
            {associated?.map(id => <option value={id} key={id}>{notebooks.find(item => item.id === id)?.name || id}</option>)}
          </select>
        </label>}
        {definitions.isSuccess && !profiles.length && <p role="status" className="text-sm">{text.noProfile}</p>}
        {definitions.isError && <p role="alert" className="text-sm">{text.failed}</p>}
        {!!profiles.length && <label className="grid gap-1 text-sm">{text.profile}
          <select aria-label={text.profile} className={quizSelect} value={definition?.id ?? ''} onChange={event => chooseProfile(event.target.value)}>
            {profiles.length > 1 && <option value="">{text.choose}</option>}{profiles.map(item => <option key={item.id} value={item.id}>{item.title}</option>)}
          </select>
        </label>}
        {!sourceReadyForQuiz && <p role="status">{text.pendingSource}</p>}
        {sourceId && !book && <p role="status">{text.linkSource}</p>}
        {!!sources.length && <fieldset className="space-y-2">
          <legend className="text-sm font-medium">{text.notebook}</legend>
          {sources.map(item => {
            const checked = direct.includes(item.id)
            const pending = !!item.status && item.status !== 'completed'
            return <label key={item.id} className="flex items-center gap-2 text-sm">
              <input type="checkbox" checked={checked} disabled={!checked && pending}
                onChange={() => setDirect(ids => checked ? ids.filter(id => id !== item.id) : [...ids, item.id])} />
              <bdi>{item.title || item.id}</bdi>{pending && <span>{text.pendingSource}</span>}
            </label>
          })}
        </fieldset>}
        {unavailable && <p role="alert">{text.pendingSource}</p>}
        {!!eligible.length && <fieldset className="space-y-2">
          <legend className="text-sm font-medium">{text.source}</legend>
          {eligible.map(file => <div key={file.id} className="space-y-2 rounded-md border p-2">
            <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={selected.includes(file.id)} onChange={event => {
              const checked = event.target.checked
              setSelected(items => checked ? [...items, file.id] : items.filter(id => id !== file.id))
            }} /><bdi>{file.filename}</bdi></label>
            {selected.includes(file.id) && session && file.mimetype === 'application/pdf' &&
              <MoodlePdfPreparation file={file} language={language} sesskey={session} pages={pdfs[file.id]?.pages} disabled={generation.isPending}
                onSelect={pages => setPdfs(values => ({ ...values, [file.id]: { id: file.id, revision: file.revision, pages } }))} />}
            {selected.includes(file.id) && session && isMoodleMedia(file.mimetype) &&
              <MoodleMediaPreparation file={file} language={language} sesskey={session} selected={media[file.id]} disabled={generation.isPending}
                onSelect={selection => setMedia(values => ({ ...values, [file.id]: selection?.wait ? undefined : selection }))} allowWait={false} />}
          </div>)}
        </fieldset>}
        {options && profile && <>
          <QuizDefaultsFields value={options} allowed={profile.allowedTypes} maximum={profile.maximum} text={text}
            onChange={patch => setOptions({ ...options, ...patch })} />
          <label className="grid gap-1 text-sm">{text.objective}
            <Input maxLength={1000} dir="auto" value={options.objective} onChange={event => setOptions({ ...options, objective: event.target.value })} />
          </label>
          <label className="grid gap-1 text-sm">{text.instructions}
            <Textarea aria-label={text.instructions} maxLength={4000} dir="auto" value={options.instructions} onChange={event => setOptions({ ...options, instructions: event.target.value })} />
          </label>
        </>}
      </fieldset>
      {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
      {generation.isPending && <p role="status" className="text-sm">{text.generating}</p>}
      {generation.isError && <p role="alert" className="text-sm text-destructive">{quizError(generation.error, text)}</p>}
      <Button size="sm" disabled={!profile || !options || !session || !sourceReady || chosen.length > 8 || generation.isPending}>{text.generate}</Button>
    </form>}
    {draft && session && <div ref={review}>
      <MoodleQuizDraft key={draft.id} id={draft.id} notebook={book} sesskey={session} initial={draft} language={language} />
    </div>}
  </section>
}
