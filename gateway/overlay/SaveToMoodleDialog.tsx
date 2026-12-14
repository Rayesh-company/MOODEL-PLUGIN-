'use client'

import { useId, useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { getWorkspaceLanguage } from '@/lib/locales'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { moodleCourseId, moodleExportsUrl, moodlePrefix } from '@/lib/moodle'
import { studyTitle } from './MoodleStudyOutput'

const labels = {
  'en-US': {
    title: 'Save to Moodle', description: 'Choose a course section and create a hidden File draft.',
    name: 'File resource name', section: 'Course section', choose: 'Choose a section', hiddenSection: 'Hidden section',
    save: 'Save hidden File', release: 'Release File', saving: 'Saving…', releasing: 'Releasing…',
    drafted: 'Hidden draft saved. Releasing it adds the result file and applies Moodle’s course and section access.',
    released: 'File released in Moodle.', releasedHidden: 'The released File is currently hidden in Moodle.', open: 'Open File in Moodle', done: 'Done', cancel: 'Cancel',
    loading: 'Loading course sections…', failed: 'Moodle could not save the File. Try again.',
    forbidden: 'Your Moodle permissions do not allow this action.', unavailable: 'A source or destination is no longer available.',
    conflict: 'The File draft or its section changed. Review it in Moodle before release.',
    cannotRelease: 'Release requires permission to change activity visibility in the selected section.',
    hidden: 'Show the section in Moodle before releasing this File.',
  },
  fa: {
    title: 'ذخیره در مودل', description: 'بخش درس را انتخاب کنید تا فایل به‌صورت پیش‌نویس پنهان ذخیره شود.',
    name: 'نام فایل در مودل', section: 'بخش درس', choose: 'یک بخش انتخاب کنید', hiddenSection: 'بخش پنهان',
    save: 'ذخیرهٔ فایل پنهان', release: 'انتشار فایل', saving: 'در حال ذخیره…', releasing: 'در حال انتشار…',
    drafted: 'پیش‌نویس پنهان ذخیره شد. با انتشار، فایل نتیجه اضافه می‌شود و دسترسی تابع تنظیمات درس و بخش مودل خواهد بود.',
    released: 'فایل در مودل منتشر شد.', releasedHidden: 'فایل منتشرشده اکنون در مودل پنهان است.', open: 'باز کردن فایل در مودل', done: 'پایان', cancel: 'انصراف',
    loading: 'در حال بارگیری بخش‌های درس…', failed: 'ذخیرهٔ فایل در مودل ممکن نشد. دوباره تلاش کنید.',
    forbidden: 'مجوزهای مودل شما اجازهٔ این عملیات را نمی‌دهد.', unavailable: 'یکی از منابع یا بخش مقصد دیگر در دسترس نیست.',
    conflict: 'پیش‌نویس فایل یا بخش آن تغییر کرده است. پیش از انتشار آن را در مودل بررسی کنید.',
    cannotRelease: 'انتشار به مجوز تغییر وضعیت نمایش فعالیت در بخش انتخاب‌شده نیاز دارد.',
    hidden: 'پیش از انتشار فایل، بخش را در مودل قابل نمایش کنید.',
  },
  ar: {
    title: 'الحفظ في مودل', description: 'اختر قسمًا من المقرر لحفظ الملف كمسودّة مخفية.',
    name: 'اسم الملف في مودل', section: 'قسم المقرر', choose: 'اختر قسمًا', hiddenSection: 'قسم مخفي',
    save: 'حفظ ملف مخفي', release: 'نشر الملف', saving: 'جارٍ الحفظ…', releasing: 'جارٍ النشر…',
    drafted: 'حُفظت المسودّة المخفية. عند النشر، يُضاف ملف النتيجة ويخضع الوصول إليه لإعدادات المقرر والقسم في مودل.',
    released: 'نُشر الملف في مودل.', releasedHidden: 'الملف منشور لكنه مخفي حاليًا في مودل.', open: 'فتح الملف في مودل', done: 'تم', cancel: 'إلغاء',
    loading: 'جارٍ تحميل أقسام المقرر…', failed: 'تعذّر حفظ الملف في مودل. حاول مرة أخرى.',
    forbidden: 'ليس لديك إذن بتنفيذ هذا الإجراء في مودل.', unavailable: 'أحد المصادر أو قسم الوجهة لم يعد متاحًا.',
    conflict: 'تغيّرت مسودّة الملف أو قسمها. راجعها في مودل قبل النشر.',
    cannotRelease: 'يلزم إذن بتغيير ظهور الأنشطة في القسم المحدد لنشر الملف.',
    hidden: 'أظهِر القسم في مودل قبل نشر هذا الملف.',
  },
}

const pages = {
  fa: {
    description: 'برای تمرین تعاملی، یک صفحهٔ پنهان در درس بسازید.',
    name: 'نام صفحه در درس', save: 'ذخیرهٔ صفحهٔ پنهان', release: 'انتشار صفحه',
    drafted: 'پیش‌نویس پنهان است. با انتشار، دانشجویان مجاز می‌توانند تمرین را در درس باز کنند.',
    evidence: 'نمایش شاهد و پیوند منبع برای دانشجویانی که به منبع در مودل دسترسی دارند',
    released: 'صفحه در درس منتشر شد.', releasedHidden: 'صفحهٔ منتشرشده اکنون پنهان است.',
    open: 'باز کردن صفحه در مودل', failed: 'ذخیرهٔ صفحه انجام نشد. دوباره تلاش کنید.',
    conflict: 'محتوا یا پیش‌نویس تغییر کرده است. آن را در مودل بررسی کنید.',
    hidden: 'ابتدا بخش درس را در مودل قابل نمایش کنید.',
  },
  ar: {
    description: 'أنشئ صفحة مخفية للمراجعة التفاعلية في المقرر.',
    name: 'اسم الصفحة', save: 'حفظ صفحة مخفية', release: 'نشر الصفحة',
    drafted: 'المسودة مخفية. بعد النشر يمكن للطلاب المصرح لهم فتح التمرين في المقرر.',
    evidence: 'عرض المقتطف ورابط المصدر للطلاب الذين يملكون صلاحية الوصول إليه في مودل',
    released: 'نُشرت الصفحة في المقرر.', releasedHidden: 'الصفحة المنشورة مخفية حاليًا.',
    open: 'فتح الصفحة في مودل', failed: 'تعذّر حفظ الصفحة. حاول مرة أخرى.',
    conflict: 'تغيّر المحتوى أو المسودة. راجعهما في مودل.', hidden: 'أظهر قسم المقرر أولاً.',
  },
  'en-US': {
    description: 'Create a hidden Moodle Page for interactive practice in this course.',
    name: 'Page name', save: 'Save hidden Page', release: 'Release Page',
    drafted: 'The draft is hidden. After release, eligible students can open the practice page in this course.',
    evidence: 'Show excerpts and links to students with access to the original Moodle sources',
    released: 'Page released in Moodle.', releasedHidden: 'The released Page is currently hidden.',
    open: 'Open Page in Moodle', failed: 'Moodle could not save the Page. Try again.',
    conflict: 'The content or draft changed. Review it in Moodle.', hidden: 'Show the course section before release.',
  },
}

interface Activity {
  id: number
  name: string
  sectionId: number
  state: 'hidden' | 'released'
  visible: boolean
  canRelease: boolean
  url: string
}

interface ExportOptions {
  module: 'resource' | 'page'
  sections: { id: number; name: string; visible: boolean }[]
  activity: Activity | null
  sesskey: string
}

class MoodleExportError extends Error {
  constructor(readonly status: number) {
    super(`Moodle File export returned ${status}`)
  }
}

function exportUrl(action: string, notebook: string, outputId: number) {
  const query = new URLSearchParams({ courseid: moodleCourseId, notebook, outputid: String(outputId), action })
  return `${moodleExportsUrl}?${query}`
}

async function json<T>(url: string, body?: URLSearchParams): Promise<T> {
  const response = await fetch(url, { cache: 'no-store', ...(body && { method: 'POST', body }) })
  if (!response.ok) throw new MoodleExportError(response.status)
  return response.json()
}

export function SaveToMoodleDialog({ notebook, output, language, onClose }: {
  notebook: string
  output: { id: number; title: string; transformationId: string }
  language?: string
  onClose: () => void
}) {
  const locale = getWorkspaceLanguage(language)
  const queryClient = useQueryClient()
  const nameId = useId()
  const sectionInputId = useId()
  const [name, setName] = useState(studyTitle(output.transformationId, output.title, language))
  const [shareEvidence, setShareEvidence] = useState(false)
  const [sectionId, setSectionId] = useState('')
  const optionsKey = ['moodle-file-export', moodlePrefix, notebook, output.id]
  const options = useQuery({
    queryKey: optionsKey,
    queryFn: () => json<ExportOptions>(exportUrl('options', notebook, output.id)),
    staleTime: 0,
    retry: false,
  })
  const change = useMutation({
    mutationFn: ({ action, body }: { action: 'stage' | 'release'; body: URLSearchParams }) =>
      json<{ activity: Activity }>(exportUrl(action, notebook, output.id), body),
    onSuccess: ({ activity }) => {
      queryClient.setQueryData<ExportOptions>(optionsKey, current => current && { ...current, activity })
    },
    onError: error => {
      if (error instanceof MoodleExportError && error.status === 409) void options.refetch()
    },
  })
  const data = options.isSuccess ? options.data : undefined
  const page = data?.module === 'page'
  const text = page ? { ...labels[locale], ...pages[locale] } : labels[locale]
  const activity = data?.activity
  const selectedSection = data?.sections.find(section => section.id === activity?.sectionId)
  const description = activity?.state === 'released' ? (activity.visible ? text.released : text.releasedHidden)
    : activity ? text.drafted : text.description
  const errors: Partial<Record<number, string>> = { 403: text.forbidden, 404: text.unavailable, 409: text.conflict }
  const error = change.error ?? options.error
  const errorMessage = error instanceof MoodleExportError ? errors[error.status] ?? text.failed : text.failed
  function submit(action: 'stage' | 'release') {
    if (!data) return
    const body = new URLSearchParams({ sesskey: data.sesskey })
    if (page) {
      body.set('format', 'page')
      if (action === 'release') {
        body.set('evidence', shareEvidence ? '1' : '0')
        body.set('language', locale.split('-')[0])
      }
    }
    if (action === 'stage') {
      body.set('name', name.trim())
      body.set('sectionid', sectionId)
    }
    change.mutate({ action, body })
  }
  return (
    <Dialog open onOpenChange={open => { if (!open) onClose() }}>
      <DialogContent className="sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>{text.title}</DialogTitle>
          <DialogDescription>{options.isPending ? text.loading : description}</DialogDescription>
        </DialogHeader>
        {error && <p role="alert" className="text-sm text-destructive">{errorMessage}</p>}
        {data && !activity && <div className="space-y-3">
          <div className="grid gap-1 text-sm font-medium">
            <label htmlFor={nameId}>{text.name}</label>
            <Input id={nameId} value={name} onChange={event => setName(event.target.value)} maxLength={255} dir="auto" />
          </div>
          <div className="grid gap-1 text-sm font-medium">
            <label htmlFor={sectionInputId}>{text.section}</label>
            <select id={sectionInputId} className="rounded-md border bg-background p-2" value={sectionId} onChange={event => setSectionId(event.target.value)}>
              <option value="">{text.choose}</option>
              {data.sections.map(section => (
                <option key={section.id} value={section.id}>{section.name}{section.visible ? '' : ` · ${text.hiddenSection}`}</option>
              ))}
            </select>
          </div>
        </div>}
        {activity && <p className="break-words text-sm font-medium" dir="auto">{activity.name}</p>}
        {page && activity?.state === 'hidden' && <label className="flex items-start gap-2 rounded-md border p-3 text-sm leading-6">
          <input type="checkbox" className="mt-1 h-4 w-4 shrink-0" checked={shareEvidence} disabled={change.isPending}
            onChange={event => setShareEvidence(event.target.checked)} />
          {pages[locale].evidence}
        </label>}
        {activity?.state === 'hidden' && !activity.canRelease && <p className="text-sm text-muted-foreground">{activity.visible ? text.conflict : text.cannotRelease}</p>}
        {activity?.state === 'hidden' && selectedSection?.visible === false && <p className="text-sm text-muted-foreground">{text.hidden}</p>}
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>{activity?.state === 'released' ? text.done : text.cancel}</Button>
          {data && !activity && <Button disabled={!name.trim() || !sectionId || change.isPending} onClick={() => submit('stage')}>
            {change.isPending ? text.saving : text.save}
          </Button>}
          {activity?.state === 'hidden' && <Button disabled={!activity.canRelease || !selectedSection?.visible || change.isPending} onClick={() => submit('release')}>
            {change.isPending ? text.releasing : text.release}
          </Button>}
          {activity?.state === 'released' && <Button asChild><a href={activity.url}>{text.open}</a></Button>}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
