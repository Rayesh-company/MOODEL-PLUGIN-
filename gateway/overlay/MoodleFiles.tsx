'use client'

import { useId, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { FileText, FolderOpen } from 'lucide-react'
import { getWorkspaceLanguage } from '@/lib/locales'
import { Button } from '@/components/ui/button'
import { MoodlePdfPreparation, moodlePdfLabels } from '@/components/sources/MoodlePdfPreparation'
import { eligibleQuizFile, MoodleQuiz } from '@/components/sources/MoodleQuiz'
import { moodleQuizLabels, quizSelect } from '@/components/sources/MoodleQuizFields'
import { isMoodleMedia, mediaBytesLimit, MoodleMediaPreparation, moodleMediaKey, moodleMediaLabels, moodleMediaRequest } from '@/components/sources/MoodleMediaPreparation'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useCreateNotebook, useNotebooks } from '@/lib/hooks/use-notebooks'
import { useTranslation } from '@/lib/hooks/use-translation'
import { moodleCourseId, moodleFilesUrl, moodleOutputsUrl, moodlePrefix } from '@/lib/moodle'

const messages = {
  'en-US': {
    title: 'Moodle files', add: 'Add from Moodle', attach: 'Add to notebook', notebook: 'Notebook',
    choose: 'Choose a notebook', description: 'Select a File resource or a file inside a Moodle Folder.',
    empty: 'No Moodle files are available in this course.', loading: 'Loading…', unavailable: 'This file is no longer available.',
    failed: 'Could not load Moodle files.', preview: 'Preview', download: 'Download', remove: 'Remove from notebook',
    cancel: 'Cancel', truncated: 'Showing the beginning of the file.', noPreview: 'Download the file to open it.',
    selectFile: 'File or Folder contents', retry: 'Try again', pending: 'Saving…', transformation: 'Transformation',
  },
  fa: {
    title: 'فایل‌های مودل', add: 'افزودن از مودل', attach: 'افزودن به دفترچه', notebook: 'دفترچه',
    choose: 'یک دفترچه انتخاب کنید', description: 'یک فایل از منابع درس یا یکی از فایل‌های پوشه‌های مودل را انتخاب کنید.',
    empty: 'فایلی در این درس در دسترس نیست.', loading: 'در حال بارگیری…', unavailable: 'این فایل دیگر در دسترس نیست.',
    failed: 'بارگیری فایل‌های مودل ممکن نشد.', preview: 'پیش‌نمایش', download: 'دریافت', remove: 'حذف از دفترچه',
    cancel: 'انصراف', truncated: 'ابتدای فایل نمایش داده شده است.', noPreview: 'برای باز کردن فایل، آن را دریافت کنید.',
    selectFile: 'محتوای فایل یا پوشه', retry: 'تلاش دوباره', pending: 'در حال ذخیره…', transformation: 'تبدیل محتوا',
  },
  ar: {
    title: 'ملفات مودل', add: 'إضافة من مودل', attach: 'إضافة إلى الدفتر', notebook: 'الدفتر',
    choose: 'اختر دفترًا', description: 'اختر ملفًا من موارد المقرر أو من أحد مجلدات مودل.',
    empty: 'لا توجد ملفات متاحة في هذا المقرر.', loading: 'جارٍ التحميل…', unavailable: 'هذا الملف لم يعد متاحًا.',
    failed: 'تعذّر تحميل ملفات مودل.', preview: 'معاينة', download: 'تنزيل', remove: 'إزالة من الدفتر',
    cancel: 'إلغاء', truncated: 'تُعرض بداية الملف.', noPreview: 'نزّل الملف لفتحه.',
    selectFile: 'محتوى الملف أو المجلد', retry: 'إعادة المحاولة', pending: 'جارٍ الحفظ…', transformation: 'تحويل المحتوى',
  },
}

export function moodleFileLabels(language?: string) {
  return messages[getWorkspaceLanguage(language)]
}

interface CourseFile {
  cmid: number
  activity: string
  kind: 'resource' | 'folder'
  fileid: number
  filename: string
  path: string
  bytes: number
  mimetype: string
  revision: string
}

export interface LinkedCourseFile extends CourseFile {
  id: number
  notebook: string
}

interface FileCollection<T> {
  files: T[]
  sesskey: string
  assistant?: string | null
}

class MoodleFileError extends Error {
  constructor(readonly status: number) {
    super(`Moodle file request returned ${status}`)
  }
}

function fileUrl(action: string, values: Record<string, string> = {}) {
  return `${moodleFilesUrl}?${new URLSearchParams({ courseid: moodleCourseId, action, ...values })}`
}

async function request<T>(action: string, values: Record<string, string> = {}, body?: URLSearchParams): Promise<T> {
  const response = await fetch(fileUrl(action, values), {
    cache: 'no-store',
    ...(body && { method: 'POST', body }),
  })
  if (!response.ok) throw new MoodleFileError(response.status)
  return response.json()
}

const refsKey = ['moodle-file-references', moodlePrefix]

export function useMoodleFileReferences(notebook?: string) {
  return useQuery({
    queryKey: [...refsKey, notebook || 'course'],
    queryFn: () => request<FileCollection<LinkedCourseFile>>('list', notebook ? { notebook } : {}),
    staleTime: 0,
    refetchInterval: 10000,
    retry: false,
  })
}

export function MoodleFilesDialog({ open, onOpenChange, onAttached, notebookId, language }: {
  open: boolean
  onOpenChange: (open: boolean) => void
  onAttached?: () => void
  notebookId?: string
  language?: string
}) {
  const queryClient = useQueryClient()
  const inputId = useId()
  const { t } = useTranslation()
  const [selected, setSelected] = useState<CourseFile | null>(null)
  const [destination, setDestination] = useState('')
  const [notebookName, setNotebookName] = useState('')
  const catalog = useQuery({
    queryKey: ['moodle-file-catalog', moodlePrefix],
    queryFn: () => request<FileCollection<CourseFile>>('catalog'),
    enabled: open,
    staleTime: 0,
    retry: false,
  })
  const { data: notebooks = [], isSuccess: notebooksLoaded } = useNotebooks(false, open && !notebookId)
  const createNotebook = useCreateNotebook()
  const text = moodleFileLabels(language)
  const notebook = notebookId || destination
  const noNotebooks = notebooksLoaded && !notebooks.length && !notebook
  const attach = useMutation({
    mutationFn: (body: URLSearchParams) => request<{ file: LinkedCourseFile }>('attach', {}, body),
    onSuccess: ({ file }, body) => {
      const sesskey = body.get('sesskey')
      if (sesskey && isMoodleMedia(file.mimetype) && file.bytes <= mediaBytesLimit) {
        void moodleMediaRequest('prepare', file, sesskey).then(manifest => {
          queryClient.setQueryData(moodleMediaKey(file), manifest)
        }).catch(() => {})
      }
      void queryClient.invalidateQueries({ queryKey: refsKey })
      close(false)
      onAttached?.()
    },
    onError: () => {
      setSelected(null)
      void catalog.refetch()
    },
  })
  function close(nextOpen: boolean) {
    if (!nextOpen) {
      setSelected(null)
      setDestination('')
      setNotebookName('')
      attach.reset()
    }
    onOpenChange(nextOpen)
  }
  function submit() {
    if (!selected || !catalog.data || !notebook) return
    attach.mutate(new URLSearchParams({
      notebook, sesskey: catalog.data.sesskey, cmid: String(selected.cmid),
      fileid: String(selected.fileid), revision: selected.revision,
    }))
  }
  return (
    <Dialog open={open} onOpenChange={close}>
      <DialogContent className="max-h-[90dvh] sm:max-w-xl">
        <DialogHeader>
          <DialogTitle>{text.add}</DialogTitle>
          <DialogDescription>{text.description}</DialogDescription>
        </DialogHeader>
        {!notebookId && noNotebooks && (
          <form className="grid gap-2 text-sm" onSubmit={event => {
            event.preventDefault()
            const name = notebookName.trim()
            if (name) createNotebook.mutate({ name }, { onSuccess: created => setDestination(created.id) })
          }}>
            <label htmlFor={inputId}>{text.notebook}</label>
            <div className="flex flex-wrap gap-2">
              <input id={inputId} className="min-w-0 flex-1 rounded-md border bg-background p-2" value={notebookName}
                onChange={event => setNotebookName(event.target.value)} placeholder={t('notebooks.namePlaceholder')} />
              <Button type="submit" variant="outline" disabled={!notebookName.trim() || createNotebook.isPending}>{t('notebooks.createNew')}</Button>
            </div>
          </form>
        )}
        {!notebookId && !noNotebooks && (
          <div className="grid gap-1 text-sm font-medium">
            <label htmlFor={inputId}>{text.notebook}</label>
            <select id={inputId} className="rounded-md border bg-background p-2" value={destination} onChange={event => setDestination(event.target.value)}>
              <option value="">{text.choose}</option>
              {notebooks.map(item => <option key={item.id} value={item.id}>{item.name}</option>)}
            </select>
          </div>
        )}
        <fieldset className="min-w-0 space-y-1 overflow-y-auto max-h-[45dvh] px-1 pb-1">
          <legend className="sr-only">{text.selectFile}</legend>
          {catalog.isPending && <p role="status">{text.loading}</p>}
          {catalog.isError && <p role="alert">{text.failed} <Button variant="link" onClick={() => void catalog.refetch()}>{text.retry}</Button></p>}
          {catalog.isSuccess && !catalog.data.files.length && <p className="text-sm text-muted-foreground">{text.empty}</p>}
          {catalog.isSuccess && catalog.data.files.map(file => (
            <label key={file.fileid} className="flex cursor-pointer items-start gap-3 rounded-md border p-2 has-checked:bg-accent">
              <input type="radio" name={inputId} checked={selected?.fileid === file.fileid && selected.revision === file.revision} onChange={() => { setSelected(file); attach.reset() }} className="mt-1" />
              {file.kind === 'folder' ? <FolderOpen aria-hidden className="mt-1 size-4 shrink-0" /> : <FileText aria-hidden className="mt-1 size-4 shrink-0" />}
              <span className="min-w-0 break-words text-sm">
                <span className="block font-medium" dir="auto">{file.filename}</span>
                <span className="block text-xs text-muted-foreground" dir="auto">{file.activity}{file.path === '/' ? '' : ` · ${file.path}`}</span>
              </span>
            </label>
          ))}
        </fieldset>
        {attach.isError && <p role="alert" className="text-sm text-destructive">{text.unavailable}</p>}
        <DialogFooter>
          <Button variant="outline" onClick={() => close(false)}>{text.cancel}</Button>
          {selected?.mimetype === 'application/pdf' && <p className="text-sm text-muted-foreground">{moodlePdfLabels(language).limits}</p>}
          {isMoodleMedia(selected?.mimetype) && <p className="text-sm text-muted-foreground">{moodleMediaLabels(language).limits}</p>}
          <Button disabled={!selected || !notebook || attach.isPending || !catalog.isSuccess} onClick={submit}>
            {attach.isPending ? text.pending : text.attach}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

export function MoodleFileReferences({ result, language }: {
  result: ReturnType<typeof useMoodleFileReferences>
  language: string
}) {
  const [selected, setSelected] = useState<LinkedCourseFile | null>(null)
  const [quiz, setQuiz] = useState(false)
  const queryClient = useQueryClient()
  const text = moodleFileLabels(language)
  const isPdf = selected?.mimetype === 'application/pdf'
  const isMedia = isMoodleMedia(selected?.mimetype)
  const preparedSource = isPdf || isMedia
  const sourceAvailable = selected && result.isSuccess && result.data.files.some(file => file.id === selected.id && file.revision === selected.revision)
  const preview = useQuery({
    queryKey: ['moodle-file-preview', moodlePrefix, selected?.id],
    queryFn: async () => {
      if (selected?.mimetype === 'text/plain' && selected.bytes <= 262144) {
        const query = new URLSearchParams({ courseid: moodleCourseId, action: 'prepared', notebook: selected.notebook, id: String(selected.id) })
        const response = await fetch(`${moodleOutputsUrl}?${query}`, { cache: 'no-store' })
        if (!response.ok) throw new MoodleFileError(response.status)
        const prepared: { text: string } = await response.json()
        return { text: prepared.text, truncated: false }
      }
      return request<{ text: string; truncated: boolean }>('preview', { id: String(selected?.id) })
    },
    enabled: selected !== null && !preparedSource,
    gcTime: 0,
    refetchInterval: 5000,
    retry: false,
  })
  const detach = useMutation({
    mutationFn: (body: URLSearchParams) => request('detach', {}, body),
    onSettled: () => queryClient.invalidateQueries({ queryKey: refsKey }),
  })
  const rows = result.isSuccess ? result.data.files : []
  return (
    <>
      {result.isSuccess && result.data.assistant && <Button asChild size="sm" variant="outline" className="mb-3 w-full">
        <a href={result.data.assistant}>{({ fa: 'ساخت دستیار دانشجو', ar: 'إنشاء مساعد للطلاب', 'en-US': 'Create student assistant' })[getWorkspaceLanguage(language)]}</a>
      </Button>}
      {!!rows.length && (
        <section aria-label={text.title} className="mb-3 space-y-2">
          <h3 className="text-xs font-medium text-muted-foreground">{text.title}</h3>
          {rows.map(file => (
            <div key={file.id} className="flex flex-wrap items-center justify-between gap-1 rounded-md border p-2">
              <Button variant="ghost" size="sm" className="min-w-0 text-start" onClick={() => { setSelected(file); setQuiz(false) }}>
                <FileText aria-hidden className="size-4 shrink-0" />
                <span className="truncate" dir="auto">{file.filename}</span>
              </Button>
              <div className="flex flex-wrap gap-1">
                <Button asChild size="sm" variant="outline"><a href={fileUrl('download', { id: String(file.id) })}>{text.download}</a></Button>
                <Button size="sm" variant="ghost" disabled={detach.isPending} onClick={() => {
                  if (result.data) detach.mutate(new URLSearchParams({ id: String(file.id), sesskey: result.data.sesskey }))
                }}>{text.remove}</Button>
              </div>
            </div>
          ))}
          {detach.isError && <p role="alert" className="text-sm text-destructive">{text.unavailable}</p>}
        </section>
      )}
      <Dialog open={selected !== null} onOpenChange={open => { if (!open) setSelected(null) }}>
        <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-2xl">
          <DialogHeader>
            <DialogTitle dir="auto">{selected?.filename ?? text.preview}</DialogTitle>
            <DialogDescription dir="auto">{selected?.activity}</DialogDescription>
          </DialogHeader>
          {selected && sourceAvailable && eligibleQuizFile(selected) && <label className="grid gap-1 text-sm">
            {text.transformation}
            <select className={quizSelect} value={quiz ? 'quiz' : 'view'} onChange={event => setQuiz(event.target.value === 'quiz')}>
              <option value="view">{text.preview}</option><option value="quiz">{moodleQuizLabels(language).generator}</option>
            </select>
          </label>}
          {quiz && selected && sourceAvailable && result.data && <MoodleQuiz notebook={selected.notebook} files={result.data.files}
            initialFile={selected.id} language={language} sesskey={result.data.sesskey} />}
          {!quiz && preparedSource && (sourceAvailable && selected && result.data ? (isPdf
            ? <MoodlePdfPreparation file={selected} sesskey={result.data.sesskey} language={language} />
            : <MoodleMediaPreparation file={selected} sesskey={result.data.sesskey} language={language} />)
            : <p role="status">{text.unavailable}</p>)}
          {!quiz && !preparedSource && preview.isPending && <p role="status">{text.loading}</p>}
          {!quiz && !preparedSource && preview.isError && <p role="status">{preview.error instanceof MoodleFileError && preview.error.status === 415 ? text.noPreview : text.unavailable}</p>}
          {!quiz && !preparedSource && preview.isSuccess && <>
            <pre dir="auto" className="max-h-[55dvh] overflow-auto whitespace-pre-wrap break-words rounded-md bg-muted p-3 text-sm">{preview.data.text}</pre>
            {preview.data.truncated && <p className="text-sm text-muted-foreground">{text.truncated}</p>}
          </>}
          {selected && ((preparedSource && sourceAvailable) || (!preparedSource && (preview.isSuccess || (preview.error instanceof MoodleFileError && preview.error.status === 415)))) && (
            <DialogFooter><Button asChild variant="outline"><a href={fileUrl('download', { id: String(selected.id) })}>{text.download}</a></Button></DialogFooter>
          )}
        </DialogContent>
      </Dialog>
    </>
  )
}
