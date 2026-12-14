'use client'

import { useEffect, useId } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { MoodleSourceOutline } from './MoodleSourceOutline'
import { getWorkspaceLanguage } from '@/lib/locales'
import { Button } from '@/components/ui/button'
import type { LinkedCourseFile } from '@/components/sources/MoodleFiles'
import { moodlePrefix } from '@/lib/moodle'

export const mediaBytesLimit = 64 * 1024 * 1024
export const isMoodleMedia = (mime?: string) => !!mime && /^(audio\/|video\/|application\/ogg$)/.test(mime)

const labels = {
  'en-US': {
    limits: 'Transcription supports recordings up to 64 MiB and 30 minutes.',
    transcript: 'Transcript', loading: 'Loading transcript…', preparing: 'Transcribing…', queued: 'Transcription queued',
    prepare: 'Prepare transcript', retry: 'Retry missing clips', waiting: 'This recording is ready to prepare.',
    progress: 'Transcribed time', incomplete: 'Missing', failed: 'Failed', silent: 'No speech', ready: 'Available',
    noSpeech: 'The recording contains no usable speech.', unreadable: 'This recording could not be decoded.',
    noAudio: 'No audio track was found.', duration: 'This recording exceeds 30 minutes. Add a shorter recording in Moodle.',
    configuration: 'Ask the site administrator to assign a Gemini Speech-to-Text model in Open Notebook.',
    unavailable: 'This recording is no longer available.', error: 'Could not finish transcription. You can retry.',
    select: 'Select the completed time ranges you want to use.', wait: 'Use the full transcript when ready', all: 'Use the full transcript',
    used: 'Recording clips used', queue: 'Queue Transformation', queueActive: 'The Transformation will run when the transcript is ready.',
    queueDone: 'The queued Transformation completed.', queueFailed: 'The queued Transformation could not finish. Review the transcript and try again.',
    changed: 'The selected pages or recording ranges are unavailable or have no usable text. Review the selections and try again.',
  },
  fa: {
    limits: 'رونویسی برای فایل‌های حداکثر ۶۴ مِبی‌بایت و ۳۰ دقیقه امکان‌پذیر است.',
    transcript: 'رونویسی', loading: 'در حال بارگیری رونویسی…', preparing: 'در حال رونویسی…', queued: 'رونویسی در صف است',
    prepare: 'آماده‌سازی رونویسی', retry: 'تلاش دوباره برای بخش‌های باقی‌مانده', waiting: 'این فایل آمادهٔ رونویسی است.',
    progress: 'زمان رونویسی‌شده', incomplete: 'پردازش‌نشده', failed: 'ناموفق', silent: 'بدون گفتار', ready: 'آماده',
    noSpeech: 'این فایل گفتار قابل استفاده‌ای ندارد.', unreadable: 'باز کردن این فایل ممکن نشد.',
    noAudio: 'در این فایل ترک صدا یافت نشد.', duration: 'این فایل بیش از ۳۰ دقیقه است. فایل کوتاه‌تری در مودل اضافه کنید.',
    configuration: 'از مدیر سامانه بخواهید یک مدل گفتار به متن Gemini در دفترچهٔ باز تنظیم کند.',
    unavailable: 'این فایل دیگر در دسترس نیست.', error: 'رونویسی کامل نشد. دوباره تلاش کنید.',
    select: 'بازه‌های زمانی آماده را برای استفاده انتخاب کنید.', wait: 'استفاده از رونویسی کامل پس از آماده‌شدن', all: 'استفاده از رونویسی کامل',
    used: 'بازه‌های استفاده‌شده', queue: 'افزودن تبدیل به صف', queueActive: 'تبدیل پس از آماده‌شدن رونویسی اجرا می‌شود.',
    queueDone: 'تبدیل در صف کامل شد.', queueFailed: 'تبدیل در صف کامل نشد. رونویسی را بررسی و دوباره تلاش کنید.',
    changed: 'صفحه‌ها یا بازه‌های انتخاب‌شده در دسترس نیستند یا متن قابل استفاده ندارند. انتخاب را بررسی و دوباره تلاش کنید.',
  },
  ar: {
    limits: 'يمكن تفريغ التسجيلات التي لا تتجاوز ٦٤ ميبيبايت و٣٠ دقيقة.',
    transcript: 'نص التسجيل', loading: 'جارٍ تحميل النص…', preparing: 'جارٍ التفريغ…', queued: 'التفريغ في قائمة الانتظار',
    prepare: 'تفريغ التسجيل', retry: 'إعادة تفريغ المقاطع المتبقية', waiting: 'التسجيل جاهز للتفريغ.',
    progress: 'مدة المقاطع المفرّغة', incomplete: 'لم تُفرّغ', failed: 'فشل', silent: 'بلا كلام', ready: 'متاح',
    noSpeech: 'لا يتضمن التسجيل كلامًا يمكن استخدامه.', unreadable: 'تعذّرت قراءة التسجيل.',
    noAudio: 'لم يُعثر على مسار صوتي.', duration: 'التسجيل أطول من ٣٠ دقيقة. أضف تسجيلًا أقصر في مودل.',
    configuration: 'اطلب من مدير الموقع تعيين نموذج Gemini لتحويل الكلام إلى نص في Open Notebook.',
    unavailable: 'هذا التسجيل لم يعد متاحًا.', error: 'تعذّر إكمال التفريغ. حاول مرة أخرى.',
    select: 'اختر المقاطع الزمنية الجاهزة التي تريد استخدامها.', wait: 'استخدام النص الكامل عند اكتماله', all: 'استخدام النص الكامل',
    used: 'مقاطع التسجيل المستخدمة', queue: 'إضافة التحويل إلى قائمة الانتظار', queueActive: 'سيبدأ التحويل حين يجهز نص التسجيل.',
    queueDone: 'اكتمل التحويل.', queueFailed: 'تعذّر إكمال التحويل. راجع نص التسجيل وحاول مرة أخرى.',
    changed: 'الصفحات أو المقاطع المحددة غير متاحة أو لا تحتوي نصًا قابلًا للاستخدام. راجع اختياراتك وحاول مجددًا.',
  },
}

export const moodleMediaLabels = (language?: string) => labels[getWorkspaceLanguage(language)]
export const mediaTime = (ms: number, precision = false) => new Date(ms).toISOString().slice(11, precision ? 23 : 19)

export interface MediaSelection {
  id: number
  revision: string
  run: string
  clips?: number[]
  wait?: boolean
}

interface Clip {
  startMs: number
  endMs: number
  state: 'pending' | 'failed' | 'complete'
  segments?: { startMs: number; endMs: number; text: string; language: string }[]
}

interface Manifest {
  run?: string
  phase: 'waiting' | 'queued' | 'running' | 'partial' | 'complete' | 'failed'
  issue?: string
  durationMs: number
  completedMs: number
  clips: Clip[]
}

class MediaError extends Error {
  constructor(readonly status: number) {
    super(`Moodle media returned ${status}`)
  }
}

export async function moodleMediaRequest(action: 'prepare' | 'status', file: LinkedCourseFile, sesskey: string, signal?: AbortSignal): Promise<Manifest> {
  const response = await fetch(`${moodlePrefix}/api/moodle/media/${action}`, {
    method: 'POST', cache: 'no-store', signal, keepalive: action === 'prepare', headers: { 'content-type': 'application/json' },
    body: JSON.stringify({ notebook: file.notebook, source: { id: file.id, revision: file.revision }, sesskey }),
  })
  if (!response.ok) throw new MediaError(response.status)
  return response.json()
}

export function moodleMediaKey(file: LinkedCourseFile) {
  return ['moodle-media', moodlePrefix, file.notebook, file.id, file.revision]
}

export function MoodleMediaPreparation({ file, language, sesskey, selected, onSelect, disabled, allowWait = true }: {
  file: LinkedCourseFile
  language?: string
  sesskey: string
  selected?: MediaSelection
  onSelect?: (selection: MediaSelection | undefined) => void
  disabled?: boolean
  allowWait?: boolean
}) {
  const prefix = useId()
  const text = moodleMediaLabels(language)
  const client = useQueryClient()
  const queryKey = moodleMediaKey(file)
  const exceedsLimit = file.bytes > mediaBytesLimit
  const query = useQuery({
    queryKey,
    queryFn: ({ signal }) => moodleMediaRequest('status', file, sesskey, signal),
    enabled: !exceedsLimit,
    retry: false,
    gcTime: 0,
    refetchInterval: 3000,
  })
  const start = useMutation({
    mutationFn: () => moodleMediaRequest('prepare', file, sesskey),
    onSuccess: manifest => client.setQueryData(queryKey, manifest),
  })
  const currentRun = query.data?.run
  useEffect(() => {
    if (query.isSuccess && selected && selected.run !== currentRun) onSelect?.(undefined)
  }, [currentRun, onSelect, query.isSuccess, selected])
  if (exceedsLimit) return <p role="status" className="text-sm">{text.limits}</p>
  if (query.isPending) return <p role="status" className="text-sm">{text.loading}</p>
  if (query.isError) {
    const status = query.error instanceof MediaError ? query.error.status : 0
    return <p role="alert" className="text-sm">{[401, 403, 404].includes(status) ? text.unavailable : text.error}</p>
  }
  const manifest = query.data
  const { phase, run, issue } = manifest
  const active = phase === 'queued' || phase === 'running'
  const selection = selected?.run === run ? selected : undefined
  const speechAvailable = manifest.clips.some(clip => !!clip.segments?.length)
  const issueText = issue === 'configuration' ? text.configuration : issue === 'duration-limit' ? text.duration
    : issue === 'no-audio' ? text.noAudio : issue === 'unreadable' ? text.unreadable : text.error
  const retryable = phase !== 'complete' && !active && !['configuration', 'duration-limit', 'no-audio', 'unreadable'].includes(issue ?? '')
  const setSelection = (value: Pick<MediaSelection, 'clips' | 'wait'>) => {
    if (run) onSelect?.({ id: file.id, revision: file.revision, run, ...value })
  }

  return <div className="min-h-0 space-y-2 text-sm">
    {active && <p role="status">{phase === 'queued' ? text.queued : text.preparing}</p>}
    {phase === 'waiting' && <p role="status">{text.waiting}</p>}
    {issue && <p role="alert">{issueText}</p>}
    {!!manifest.durationMs && <p>{text.progress} <bdi>{mediaTime(manifest.completedMs)} / {mediaTime(manifest.durationMs)}</bdi></p>}
    {phase === 'complete' && !speechAvailable && <p role="status">{text.noSpeech}</p>}
    {allowWait && onSelect && run && (active || phase === 'waiting' || selection?.wait) && <label className="flex items-center gap-2">
      <input type="checkbox" disabled={disabled} checked={selection?.wait ?? false} onChange={event => {
        if (event.target.checked) setSelection({ wait: true })
        else onSelect(undefined)
      }} />{text.wait}
    </label>}
    {onSelect && phase === 'complete' && speechAvailable && !selection?.wait && <label className="flex items-center gap-2">
      <input type="checkbox" disabled={disabled} checked={selection?.clips?.length === manifest.clips.length} onChange={event => {
        setSelection({ clips: event.target.checked ? manifest.clips.map(clip => clip.startMs) : [] })
      }} />{text.all}
    </label>}
    {onSelect && speechAvailable && <p>{text.select}</p>}
    <MoodleSourceOutline prefix={prefix} language={language} entries={manifest.clips.filter(clip => clip.state === 'complete').map(clip => ({
      key: clip.startMs, location: mediaTime(clip.startMs), text: clip.segments?.[0]?.text,
    }))} />
    {!!manifest.clips.length && <ul className={onSelect ? 'space-y-1' : 'max-h-[45dvh] space-y-1 overflow-y-auto'}>
      {manifest.clips.map(clip => {
        const status = clip.state === 'complete' ? (clip.segments?.length ? text.ready : text.silent)
          : clip.state === 'failed' ? text.failed : text.incomplete
        const summary = <><bdi>{mediaTime(clip.startMs)}–{mediaTime(clip.endMs)}</bdi> · {status}</>
        return <li key={clip.startMs} id={prefix + clip.startMs} tabIndex={-1} className="scroll-mt-3 rounded-md border p-2 focus:border-primary focus:ring-1 focus:ring-inset focus:ring-primary">
          {onSelect && <label className="flex items-center gap-2">
            <input type="checkbox" disabled={disabled || selection?.wait || clip.state !== 'complete' || !speechAvailable}
              checked={selection?.clips?.includes(clip.startMs) ?? false} onChange={event => {
                const next = new Set(selection?.clips)
                if (event.target.checked) next.add(clip.startMs)
                else next.delete(clip.startMs)
                setSelection({ clips: [...next].sort((a, b) => a - b) })
              }} /><span>{summary}</span>
          </label>}
          {clip.segments?.length ? <details>
            <summary className="cursor-pointer py-1 text-primary">{onSelect ? clip.segments[0].text.slice(0, 66) : summary}</summary>
            <ul className="mt-2 space-y-1">
              {clip.segments.map(segment => <li key={segment.startMs} className="rounded-md bg-muted p-2">
                <bdi className="text-xs text-muted-foreground">{mediaTime(segment.startMs, true)}–{mediaTime(segment.endMs, true)} · {segment.language}</bdi>
                <p dir="auto" lang={segment.language} className="whitespace-pre-wrap break-words">{segment.text}</p>
              </li>)}
            </ul>
          </details> : !onSelect && <p>{summary}</p>}
        </li>
      })}
    </ul>}
    {retryable && <Button type="button" size="sm" variant="outline" disabled={disabled || start.isPending} onClick={() => start.mutate()}>
      {phase === 'waiting' ? text.prepare : text.retry}
    </Button>}
    {start.isError && <p role="alert">{text.error}</p>}
  </div>
}
