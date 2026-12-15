'use client'

import { useId } from 'react'
import { useQuery } from '@tanstack/react-query'
import { MoodleSourceOutline } from './MoodleSourceOutline'
import { getWorkspaceLanguage } from '@/lib/locales'
import { Button } from '@/components/ui/button'
import { moodlePrefix } from '@/lib/moodle'
import type { LinkedCourseFile } from '@/components/sources/MoodleFiles'

const pdfMiBLimit = process.env.NEXT_PUBLIC_MOODLE_PLUS_PDF_STREAM === '1' ? 100 : 12
export const pdfBytesLimit = pdfMiBLimit * 1024 * 1024
const labels = {
  'en-US': {
    limits: `PDF text preparation supports up to ${pdfMiBLimit} MiB and 500 pages per file.`,
    loading: 'Preparing PDF pages…', retry: 'Retry preparation', busy: 'Another PDF is being prepared. Try again shortly.',
    failed: 'PDF preparation was interrupted. Try again.', unavailable: 'This PDF revision is no longer available.',
    corrupt: 'This PDF could not be opened. Replace it with a readable copy in Moodle.',
    password: 'This PDF requires a password. Add an unlocked copy in Moodle.',
    pageLimit: 'This PDF exceeds 500 pages. Split it in Moodle and add the parts you need.',
    count: (count: number) => `${count} pages`, page: (number: number) => `Page ${number}`,
    select: 'Select the pages you want to use.', selection: 'PDF pages used',
    selectAll: 'Select all pages with usable text',
    readable: 'Readable', blank: 'Blank', unreadable: 'Unreadable', unprocessed: 'Unprocessed',
    recovery: 'Local corrections', symbols: 'Recovered symbols', order: 'Reading order corrections',
    ocr: 'OCR required', partial: 'Partial text. Images or symbols may be missing.',
    coverage: (usable: number, partial: number) => `Text available on ${usable} pages, including ${partial} with partial text.`,
    textLimit: 'Unprocessed. This portion exceeds the text processing limit.',
    noText: 'No pages with usable text. Retry preparation or replace the PDF in Moodle.',
  },
  fa: {
    limits: `هر فایل PDF می‌تواند تا ${pdfMiBLimit.toLocaleString('fa')} مِبی‌بایت و ۵۰۰ صفحه داشته باشد.`,
    loading: 'در حال آماده‌سازی صفحات PDF…', retry: 'تلاش دوباره', busy: 'فایل PDF دیگری در حال آماده‌سازی است. کمی بعد دوباره تلاش کنید.',
    failed: 'آماده‌سازی PDF متوقف شد. دوباره تلاش کنید.', unavailable: 'این نسخه از PDF دیگر در دسترس نیست.',
    corrupt: 'باز کردن PDF ممکن نشد. آن را با نسخه‌ای سالم در مودل جایگزین کنید.',
    password: 'این PDF رمز عبور دارد. نسخهٔ بدون رمز را در مودل اضافه کنید.',
    pageLimit: 'این PDF بیش از ۵۰۰ صفحه دارد. آن را در مودل تقسیم کنید و بخش‌های موردنیاز را اضافه کنید.',
    count: (count: number) => `${count.toLocaleString('fa')} صفحه`, page: (number: number) => `صفحهٔ ${number.toLocaleString('fa')}`,
    select: 'صفحه‌هایی را که می‌خواهید استفاده کنید انتخاب کنید.', selection: 'صفحه‌های PDF استفاده‌شده',
    selectAll: 'انتخاب همهٔ صفحات قابل استفاده',
    readable: 'خوانا', blank: 'خالی', unreadable: 'ناخوانا', unprocessed: 'پردازش‌نشده',
    recovery: 'اصلاحات محلی', symbols: 'نمادهای بازیابی‌شده', order: 'اصلاح ترتیب خواندن',
    ocr: 'نیازمند خواندن متن از تصویر (OCR)', partial: 'متن ناقص است. ممکن است تصویرها یا نمادها خوانده نشده باشند.',
    coverage: (usable: number, partial: number) => `متن ${usable.toLocaleString('fa')} صفحه در دسترس است. از این میان متن ${partial.toLocaleString('fa')} صفحه ناقص است.`,
    textLimit: 'پردازش‌نشده. متن این بخش از حد پردازش بیشتر است.',
    noText: 'هیچ صفحه‌ای با متن قابل استفاده وجود ندارد. دوباره تلاش کنید یا فایل را در مودل جایگزین کنید.',
  },
  ar: {
    limits: `يمكن تجهيز النص من ملفات PDF حتى ${pdfMiBLimit.toLocaleString('ar-u-nu-arab')} ميبيبايت و٥٠٠ صفحة لكل ملف.`,
    loading: 'جارٍ تجهيز صفحات PDF…', retry: 'إعادة التجهيز', busy: 'يُجهّز ملف PDF آخر حاليًا. حاول مجددًا بعد قليل.',
    failed: 'توقّف تجهيز PDF. حاول مرة أخرى.', unavailable: 'هذه النسخة من ملف PDF لم تعد متاحة.',
    corrupt: 'تعذّر فتح هذا الملف. استبدله في مودل بنسخة قابلة للقراءة.',
    password: 'هذا الملف محمي بكلمة مرور. أضف نسخة غير مقفلة في مودل.',
    pageLimit: 'يتجاوز الملف ٥٠٠ صفحة. قسّمه في مودل وأضف الأجزاء التي تحتاج إليها.',
    count: (count: number) => `الصفحات: ${count.toLocaleString('ar')}`, page: (number: number) => `الصفحة ${number.toLocaleString('ar')}`,
    select: 'اختر الصفحات التي تريد استخدامها.', selection: 'صفحات PDF المستخدمة',
    selectAll: 'تحديد كل الصفحات التي تحتوي على نص قابل للاستخدام',
    readable: 'قابلة للقراءة', blank: 'فارغة', unreadable: 'غير قابلة للقراءة', unprocessed: 'لم تُعالج',
    recovery: 'تصحيحات محلية', symbols: 'الرموز المستعادة', order: 'تصحيح ترتيب القراءة',
    ocr: 'تحتاج إلى التعرّف على النص (OCR)', partial: 'النص جزئي. قد تكون بعض الصور أو الرموز مفقودة.',
    coverage: (usable: number, partial: number) => `يتوفر النص في ${usable.toLocaleString('ar')} صفحة، منها ${partial.toLocaleString('ar')} بنص جزئي.`,
    textLimit: 'لم تُعالج الصفحة. يتجاوز نص هذا الجزء الحد الأقصى للمعالجة.',
    noText: 'لا توجد صفحات بنص قابل للاستخدام. أعد التجهيز أو استبدل الملف في مودل.',
  },
}

export function moodlePdfLabels(language?: string) {
  return labels[getWorkspaceLanguage(language)]
}

export interface PdfSelection {
  id: number
  revision: string
  pages: number[]
}

interface PdfPage {
  number: number
  status: 'readable' | 'blank' | 'unreadable' | 'unprocessed'
  reason?: 'ocr-required' | 'text-limit' | 'page-error' | 'interrupted'
  text?: string
  recovered?: number
  orderEdits?: [number, string, string][]
}

interface Manifest {
  issue?: 'corrupt' | 'password' | 'page-limit' | 'file-limit' | 'interrupted'
  pageCount?: number
  pages: PdfPage[]
}

class PdfError extends Error {
  constructor(readonly status: number) {
    super(`Moodle PDF preparation returned ${status}`)
  }
}

export function MoodlePdfPreparation({ file, language, sesskey, pages, onSelect, disabled }: {
  file: LinkedCourseFile
  language?: string
  sesskey: string
  pages?: number[]
  onSelect?: (pages: number[]) => void
  disabled?: boolean
}) {
  const prefix = useId()
  const text = moodlePdfLabels(language)
  const exceedsLimit = file.bytes > pdfBytesLimit
  const pdf = useQuery({
    queryKey: ['moodle-pdf-preparation', moodlePrefix, file.notebook, file.id, file.revision],
    queryFn: async ({ signal }): Promise<Manifest> => {
      const response = await fetch(`${moodlePrefix}/api/moodle/pdf/prepare`, {
        method: 'POST', cache: 'no-store', signal, headers: { 'content-type': 'application/json' },
        body: JSON.stringify({ notebook: file.notebook, source: { id: file.id, revision: file.revision }, sesskey }),
      })
      if (!response.ok) throw new PdfError(response.status)
      return response.json()
    },
    enabled: !exceedsLimit,
    gcTime: 0,
    retry: false,
    refetchOnWindowFocus: false,
  })
  if (exceedsLimit) return <p role="status" className="text-sm">{text.limits}</p>
  if (pdf.isFetching) return <p role="status" className="text-sm">{text.loading}</p>
  const retry = <Button type="button" size="sm" variant="outline" disabled={disabled} onClick={() => {
    void pdf.refetch()
  }}>{text.retry}</Button>
  if (pdf.isError) {
    const status = pdf.error instanceof PdfError ? pdf.error.status : 0
    const message = status === 413 ? text.limits : status === 503 ? text.busy
      : [401, 403, 404].includes(status) ? text.unavailable : text.failed
    return <div className="space-y-2"><p role="alert" className="text-sm">{message}</p>{retry}</div>
  }
  if (!pdf.isSuccess) return null
  const issues = { corrupt: text.corrupt, password: text.password, 'page-limit': text.pageLimit,
    'file-limit': text.limits, interrupted: text.failed }
  if (pdf.data.issue) return <div className="space-y-2">
    <p role="alert" className="text-sm">{issues[pdf.data.issue]}</p>{retry}
  </div>
  const available = pdf.data.pages.filter(page => page.text?.trim())
  const usable = available.length > 0
  const hasGaps = pdf.data.pages.some(page => page.status === 'unprocessed' || page.status === 'unreadable')
  return <div className="min-h-0 space-y-2 text-sm">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <p>{text.count(pdf.data.pageCount ?? pdf.data.pages.length)}{onSelect && usable && ` · ${text.select}`}</p>
      {onSelect && usable && <Button type="button" size="sm" variant="outline"
        disabled={disabled || available.every(page => pages?.includes(page.number))}
        onClick={() => onSelect(available.map(page => page.number))}>
        {text.selectAll}
      </Button>}
    </div>
    {hasGaps && usable && <p role="status">{text.coverage(available.length,
      available.filter(page => page.status === 'unprocessed').length)}</p>}
    <MoodleSourceOutline prefix={prefix} language={language} entries={available.map(page => ({ key: page.number, location: text.page(page.number), text: page.text }))} />
    <ul className={onSelect ? 'space-y-1' : 'max-h-[50dvh] space-y-1 overflow-y-auto'}>
      {pdf.data.pages.map(page => {
        const status = page.reason === 'ocr-required' ? (page.text ? text.partial : text.ocr)
          : page.reason === 'text-limit' ? text.textLimit : text[page.status]
        const summary = <><span className="font-medium">{text.page(page.number)}</span> · {status}</>
        return <li key={page.number} id={prefix + page.number} tabIndex={-1} className="scroll-mt-3 rounded-md border p-2 focus:border-primary focus:ring-1 focus:ring-inset focus:ring-primary">
          {onSelect && <label className="flex items-center gap-2">
            <input type="checkbox" checked={pages?.includes(page.number) ?? false} disabled={disabled || !page.text?.trim()} onChange={event => {
              const next = new Set(pages)
              if (event.target.checked) next.add(page.number)
              else next.delete(page.number)
              onSelect([...next].sort((a, b) => a - b))
            }} />
            <span>{summary}</span>
          </label>}
          {page.text ? <details>
            <summary className="cursor-pointer py-1 text-primary">{onSelect ? page.text.slice(0, 66) : summary}</summary>
            <pre dir="auto" className="mt-2 whitespace-pre-wrap break-words rounded-md bg-muted p-2">{page.text}</pre>
          </details> : !onSelect && <p>{summary}</p>}
          {page.text && !!(page.recovered || page.orderEdits?.length) && <details className="mt-1 text-xs">
            <summary className="cursor-pointer">{text.recovery}</summary>
            {!!page.recovered && <p>{text.symbols} · {page.recovered.toLocaleString(getWorkspaceLanguage(language))}</p>}
            {!!page.orderEdits?.length && <ul aria-label={text.order}>
              {page.orderEdits.map(([offset, before, after]) => <li key={offset} dir="ltr">
                <bdi>{before}</bdi> → <bdi>{after}</bdi>
              </li>)}
            </ul>}
          </details>}
        </li>
      })}
    </ul>
    {!usable && <p role="status">{text.noText}</p>}
    {hasGaps && retry}
  </div>
}
