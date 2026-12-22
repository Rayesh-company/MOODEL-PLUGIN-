'use client'

import { useEffect, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { getWorkspaceLanguage } from '@/lib/locales'
import { Button } from '@/components/ui/button'
import { MoodleQuiz, quizTransformation, type QuizSource } from './MoodleQuiz'
import { moodleQuizLabels } from './MoodleQuizFields'
import { MoodleAssistant } from './MoodleAssistant'
import { assistantTool, MoodleToolPicker } from './MoodleToolPicker'
import { MarkdownRenderer } from '@/components/ui/markdown-renderer'
import { studyTitle, MoodleStudyOutput } from './MoodleStudyOutput'
import { SaveToMoodleDialog } from '@/components/sources/SaveToMoodleDialog'
import { MoodlePdfPreparation, moodlePdfLabels, pdfBytesLimit, type PdfSelection } from '@/components/sources/MoodlePdfPreparation'
import { isMoodleMedia, mediaBytesLimit, mediaTime, MoodleMediaPreparation, moodleMediaLabels, type MediaSelection } from '@/components/sources/MoodleMediaPreparation'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { transformationsApi } from '@/lib/api/transformations'
import { moodleCourseId, moodleOutputsUrl, moodlePrefix } from '@/lib/moodle'
import type { LinkedCourseFile } from '@/components/sources/MoodleFiles'

const sourceBytesLimit = 262144
const strings = {
  'en-US': {
    open: 'Open beside chat', run: 'Notebook tools', results: 'Transformation results', description: 'Choose a tool, then select your materials.',
    sources: 'Moodle sources', transformation: 'Transformation', choose: 'Choose a Transformation', generate: 'Generate',
    cancel: 'Cancel', saveToMoodle: 'Save to Moodle', running: 'Generating…', loading: 'Loading…', download: 'Download',
    failed: 'The Transformation could not finish. You can try again with the same selections.',
    unavailable: 'A source used by this result is no longer available.',
    edited: 'The Transformation changed during generation. Review the selection and run it again.',
    tooLarge: 'Select up to eight files and a total of 256 KiB of text.',
  },
  fa: {
    open: 'باز کردن کنار گفت‌وگو', run: 'ابزارهای دفترچه', results: 'نتیجه‌های تبدیل محتوا', description: 'ابزار را انتخاب کنید و سپس منابع را مشخص کنید.',
    sources: 'منابع مودل', transformation: 'تبدیل محتوا', choose: 'یک روش تبدیل انتخاب کنید', generate: 'تولید',
    cancel: 'انصراف', saveToMoodle: 'ذخیره در مودل', running: 'در حال تولید…', loading: 'در حال بارگیری…', download: 'دریافت',
    failed: 'تبدیل کامل نشد. می‌توانید با همین انتخاب‌ها دوباره تلاش کنید.',
    unavailable: 'یکی از منابع استفاده‌شده در این نتیجه دیگر در دسترس نیست.',
    edited: 'روش تبدیل هنگام اجرا تغییر کرد. انتخاب خود را بررسی و دوباره اجرا کنید.',
    tooLarge: 'حداکثر هشت فایل با مجموع ۲۵۶ کیبی‌بایت متن انتخاب کنید.',
  },
  ar: {
    open: 'فتح بجوار المحادثة', run: 'أدوات الدفتر', results: 'نتائج تحويل المحتوى', description: 'اختر الأداة ثم المصادر.',
    sources: 'مصادر مودل', transformation: 'تحويل المحتوى', choose: 'اختر طريقة تحويل', generate: 'إنشاء',
    cancel: 'إلغاء', saveToMoodle: 'الحفظ في مودل', running: 'جارٍ الإنشاء…', loading: 'جارٍ التحميل…', download: 'تنزيل',
    failed: 'تعذّر إكمال التحويل. يمكنك المحاولة مجددًا بالاختيارات نفسها.',
    unavailable: 'أحد المصادر المستخدمة في هذه النتيجة لم يعد متاحًا.',
    edited: 'تغيّرت طريقة التحويل أثناء التشغيل. راجع الاختيار وشغّل التحويل مرة أخرى.',
    tooLarge: 'اختر ثمانية ملفات كحد أقصى وبمجموع لا يتجاوز ٢٥٦ كيبيبايت من النص.',
  },
}

interface Output {
  id: number
  title: string
  transformationId: string
  definitionRevision: string
  modelId: string | null
  created: number
}

class TransformationError extends Error {
  constructor(readonly status: number) {
    super(`Moodle Transformation returned ${status}`)
  }
}

function outputUrl(action: string, notebook: string, id?: number) {
  const query = new URLSearchParams({ courseid: moodleCourseId, notebook, action })
  if (id !== undefined) query.set('id', String(id))
  return `${moodleOutputsUrl}?${query}`
}

async function json<T>(url: string, options?: RequestInit): Promise<T> {
  const request = await fetch(url, { cache: 'no-store', ...options })
  if (!request.ok) throw new TransformationError(request.status)
  return request.json()
}

export function MoodleTransformations({ notebook, files, sources = [], language, onTransform }: {
  onTransform?: (sourceId: string) => void
  sources?: QuizSource[]
  notebook: string
  files: LinkedCourseFile[]
  language?: string
}) {
  const locale = getWorkspaceLanguage(language)
  const text = strings[locale]
  const action = { fa: 'تبدیل محتوا', ar: 'تحويل المحتوى', 'en-US': 'Transform content' }[locale]
  const batch = { fa: 'تبدیل گروهی و فایل‌های مودل', ar: 'تحويل جماعي وملفات مودل', 'en-US': 'Batch and Moodle files' }[locale]
  const first = sources.find(item => !item.status || ['completed', 'ready'].includes(item.status)) ?? sources[0]
  const mediaText = moodleMediaLabels(language)
  const time = new Intl.DateTimeFormat(getWorkspaceLanguage(language), { dateStyle: 'medium', timeStyle: 'short' })
  const queryClient = useQueryClient()
  const [dialogOpen, setDialogOpen] = useState(false)
  const [selectedSources, setSelectedSources] = useState<number[]>([])
  const [pdfs, setPdfs] = useState<Record<number, PdfSelection>>({})
  const [recordings, setRecordings] = useState<Record<number, MediaSelection | undefined>>({})
  const [queueToken, setQueueToken] = useState('')
  const [transformationId, setTransformationId] = useState('')
  const assistantSelected = transformationId === assistantTool
  const quizSelected = transformationId === quizTransformation
  const [activeOutput, setActiveOutput] = useState<Output | null>(null)
  const [exportOutput, setExportOutput] = useState<Output | null>(null)
  const eligible = files.filter(file => (file.mimetype === 'text/plain' && file.bytes <= sourceBytesLimit)
    || (file.mimetype === 'application/pdf' && file.bytes <= pdfBytesLimit)
    || (isMoodleMedia(file.mimetype) && file.bytes <= mediaBytesLimit))
  const quizOnly = sources.length > 1 && !eligible.length
  const selected = eligible.filter(file => selectedSources.includes(file.id))
  const selectedPdfs = selected.filter(file => file.mimetype === 'application/pdf')
  const pdfSelections = selectedPdfs.flatMap(file => {
    const selection = pdfs[file.id]
    return selection?.pages.length && selection.revision === file.revision ? [selection] : []
  })
  const missingSources = selectedSources.length !== selected.length
  const selectedRecordings = selected.filter(file => isMoodleMedia(file.mimetype))
  const mediaSelections = selectedRecordings.flatMap(file => {
    const selection = recordings[file.id]
    return selection?.revision === file.revision && (selection.wait || selection.clips?.length) ? [selection] : []
  })
  const willQueue = mediaSelections.some(source => source.wait)
  const exceedsLimit = selected.length > 8 || selected.reduce((total, file) => total + (file.mimetype === 'text/plain' ? file.bytes : 0), 0) > sourceBytesLimit
  const listKey = ['moodle-transformation-results', moodlePrefix, notebook]
  const outputs = useQuery({
    queryKey: listKey,
    queryFn: () => json<{ outputs: Output[]; sesskey: string }>(outputUrl('list', notebook)),
    staleTime: 0,
    refetchInterval: 10000,
    retry: false,
  })
  const definitions = useQuery({
    queryKey: ['moodle-transformation-catalog', moodlePrefix],
    queryFn: transformationsApi.list,
    enabled: dialogOpen,
    staleTime: 0,
    retry: false,
  })
  const preview = useQuery({
    queryKey: ['moodle-transformation-output', moodlePrefix, notebook, activeOutput?.id],
    queryFn: () => json<{ output: Output & { text: string; pdfSources: PdfSelection[]; mediaSources: MediaSelection[] }; canSave: boolean }>(outputUrl('read', notebook, activeOutput?.id)),
    enabled: activeOutput !== null,
    staleTime: 0,
    gcTime: 0,
    refetchInterval: 5000,
    retry: false,
  })
  const runUrl = `${moodlePrefix}/api/moodle/transformations/run`
  const queued = useQuery({
    queryKey: ['moodle-recording-transformation-queue', moodlePrefix, queueToken],
    queryFn: () => json<{ phase: 'queued' | 'complete' | 'failed'; status?: number }>(runUrl, {
      method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ queued: queueToken }),
    }),
    enabled: !!queueToken,
    refetchInterval: query => query.state.data?.phase === 'queued' && !query.state.error ? 3000 : false,
    retry: false,
  })
  useEffect(() => {
    if (queued.data?.phase === 'complete') {
      void queryClient.invalidateQueries({ queryKey: ['moodle-transformation-results', moodlePrefix, notebook] })
    }
  }, [notebook, queryClient, queued.data?.phase])
  const run = useMutation({
    mutationFn: () => json<{ output?: Output; queued?: string }>(runUrl, {
      method: 'POST',
      headers: { 'content-type': 'application/json' },
      body: JSON.stringify({ notebook, sources: selected.map(file => file.id), pdfs: pdfSelections, recordings: mediaSelections, transformationId, sesskey: outputs.data?.sesskey }),
    }),
    onSuccess: payload => {
      void queryClient.invalidateQueries({ queryKey: listKey })
      setDialogOpen(false)
      if (payload.output) setActiveOutput(payload.output)
      if (payload.queued) setQueueToken(payload.queued)
    },
  })
  const rows = outputs.isSuccess ? outputs.data.outputs : []
  const errors: Partial<Record<number, string>> = { 404: text.unavailable, 409: text.edited, 413: text.tooLarge, 422: mediaText.changed, 503: moodlePdfLabels(language).busy }
  const errorMessage = run.error instanceof TransformationError ? errors[run.error.status] ?? text.failed : text.failed


  return (
    <section className="mb-3 space-y-2" aria-label={text.results}>
      {first && onTransform && <Button size="sm" onClick={() => onTransform(first.id)}>{action}</Button>}
      {(!first || eligible.length > 0 || sources.length > 1) && <Button variant="outline" size="sm" disabled={run.isPending} onClick={() => {
        setTransformationId(quizOnly ? quizTransformation : '')
        run.reset()
        setPdfs({})
        setRecordings({})
        setSelectedSources(selected.map(file => file.id))
        setDialogOpen(true)
      }}>{quizOnly ? moodleQuizLabels(language).generator : first ? batch : action}</Button>}
      {!!queueToken && <p role="status" className="text-sm text-muted-foreground">{
        queued.isError || queued.data?.phase === 'failed' ? mediaText.queueFailed
          : queued.data?.phase === 'complete' ? mediaText.queueDone : mediaText.queueActive
      }</p>}
      {!!rows.length && <div className="space-y-1">
        <h3 className="text-xs font-medium text-muted-foreground">{text.results}</h3>
        {rows.map(output => (
          <Button key={output.id} variant="ghost" size="sm" className="h-auto w-full flex-wrap justify-between gap-x-3 gap-y-1 py-2 text-start" onClick={() => setActiveOutput(output)}>
            <span className="min-w-0 truncate" dir="auto">{studyTitle(output.transformationId, output.title, language)}</span>
            {!!output.created && <time className="text-xs font-normal text-muted-foreground">{time.format(output.created * 1000)}</time>}
          </Button>
        ))}
      </div>}
      <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
        <DialogContent className="flex max-h-[92dvh] flex-col gap-4 p-4 sm:max-w-2xl sm:p-6">
          <DialogHeader>
            <DialogTitle>{quizOnly ? moodleQuizLabels(language).generator : text.run}</DialogTitle>
            {!quizOnly && <DialogDescription>{text.description}</DialogDescription>}
          </DialogHeader>
          <div className="min-h-0 space-y-4 overflow-y-auto p-0.5">
            {definitions.isPending && <p role="status">{text.loading}</p>}
            {!quizOnly && definitions.isSuccess && <MoodleToolPicker profiles={definitions.data}
              quiz={{ id: quizTransformation, title: moodleQuizLabels(language).generator }} selected={[transformationId]}
              language={language} label={text.transformation} disabled={run.isPending}
              onChange={ids => setTransformationId(ids[0])} />}
            {definitions.isError && <p role="alert" className="text-sm text-destructive">{text.failed}</p>}
            {assistantSelected ? <MoodleAssistant books={[notebook]} language={language} /> : quizSelected ? <MoodleQuiz key={notebook} notebook={notebook} sources={sources} files={files}
              sesskey={outputs.data?.sesskey} language={language} /> : <>
            {!!transformationId && !!eligible.length && <fieldset className="min-w-0 space-y-1 overflow-y-auto max-h-[32dvh]">
              <legend className="text-sm font-medium">{text.sources}</legend>
              {eligible.map(file => (
                <div key={file.id} className="space-y-2 rounded-md border p-2">
                  <label className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={selectedSources.includes(file.id)} disabled={run.isPending} onChange={event => {
                      const checked = event.target.checked
                      setSelectedSources(values => checked ? [...values, file.id] : values.filter(id => id !== file.id))
                      if (!checked) setPdfs(values => ({ ...values, [file.id]: { id: file.id, revision: file.revision, pages: [] } }))
                      if (!checked && isMoodleMedia(file.mimetype)) setRecordings(values => ({ ...values, [file.id]: undefined }))
                    }} />
                    <span dir="auto" className="min-w-0 [overflow-wrap:anywhere]">{file.filename}</span>
                  </label>
                  {dialogOpen && file.mimetype === 'application/pdf' && selectedSources.includes(file.id) && outputs.data?.sesskey &&
                    <MoodlePdfPreparation file={file} language={language} sesskey={outputs.data.sesskey} disabled={run.isPending}
                      pages={pdfs[file.id]?.revision === file.revision ? pdfs[file.id].pages : []}
                      onSelect={pages => setPdfs(values => ({ ...values, [file.id]: { id: file.id, revision: file.revision, pages } }))} />}
                  {dialogOpen && isMoodleMedia(file.mimetype) && selectedSources.includes(file.id) && outputs.data?.sesskey &&
                    <MoodleMediaPreparation file={file} language={language} sesskey={outputs.data.sesskey} disabled={run.isPending}
                      selected={recordings[file.id]?.revision === file.revision ? recordings[file.id] : undefined}
                      onSelect={selection => setRecordings(values => ({ ...values, [file.id]: selection }))} />}
                </div>
              ))}
            </fieldset>}
            {exceedsLimit && <p role="alert" className="text-sm text-destructive">{text.tooLarge}</p>}
            {missingSources && <p role="alert" className="text-sm text-destructive">{text.unavailable}</p>}
            {run.isError && <p role="alert" className="text-sm text-destructive">{errorMessage}</p>}
            </>}
          </div>
          <DialogFooter className="flex-row flex-wrap justify-end border-t pt-3">
            <Button variant="outline" onClick={() => setDialogOpen(false)}>{text.cancel}</Button>
            {!assistantSelected && !quizSelected && !!eligible.length && <Button disabled={!selected.length || missingSources || exceedsLimit || pdfSelections.length !== selectedPdfs.length || mediaSelections.length !== selectedRecordings.length || !definitions.data?.some(item => item.id === transformationId && !item.quiz_profile) || !outputs.data?.sesskey || run.isPending} onClick={() => run.mutate()}>
              {run.isPending ? text.running : willQueue ? mediaText.queue : text.generate}
            </Button>}
          </DialogFooter>
        </DialogContent>
      </Dialog>
      <Dialog open={activeOutput !== null} onOpenChange={open => { if (!open) setActiveOutput(null) }}>
        <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-2xl">
          <DialogHeader><DialogTitle dir="auto">{activeOutput ? studyTitle(activeOutput.transformationId, activeOutput.title, language) : text.results}</DialogTitle></DialogHeader>
          {preview.isPending && <p role="status">{text.loading}</p>}
          {preview.isError && <p role="status">{text.unavailable}</p>}
          {preview.isSuccess && <>
            <div className="min-w-0 max-h-[55dvh] overflow-auto">
              <MoodleStudyOutput key={preview.data.output.id} content={preview.data.output.text}>
                <MarkdownRenderer>{preview.data.output.text}</MarkdownRenderer>
              </MoodleStudyOutput>
            </div>
            {!!preview.data.output.pdfSources.length && <ul aria-label={moodlePdfLabels(language).selection} className="max-h-24 space-y-1 overflow-y-auto text-sm text-muted-foreground">
              {preview.data.output.pdfSources.map(source => <li key={source.id}>
                <span dir="auto">{files.find(file => file.id === source.id)?.filename}</span> · {source.pages.map(moodlePdfLabels(language).page).join(', ')}
              </li>)}
            </ul>}
            {!!preview.data.output.mediaSources.length && <ul aria-label={mediaText.used} className="max-h-24 space-y-1 overflow-y-auto text-sm text-muted-foreground">
              {preview.data.output.mediaSources.map(source => <li key={source.id}>
                <span dir="auto">{files.find(file => file.id === source.id)?.filename}</span> · <bdi>{source.clips?.map(offset => mediaTime(offset)).join(', ')}</bdi>
              </li>)}
            </ul>}
            <DialogFooter>
              <Button asChild variant="outline"><a href={outputUrl('download', notebook, preview.data.output.id)}>{text.download}</a></Button>
              {preview.data.canSave && <Button onClick={() => {
                setExportOutput(preview.data.output)
                setActiveOutput(null)
              }}>{text.saveToMoodle}</Button>}
            </DialogFooter>
          </>}
        </DialogContent>
      </Dialog>
      {exportOutput && <SaveToMoodleDialog notebook={notebook} output={exportOutput} language={language} onClose={() => setExportOutput(null)} />}
    </section>
  )
}
