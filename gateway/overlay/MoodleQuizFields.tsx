'use client'

import { getWorkspaceLanguage } from '@/lib/locales'
import { Input } from '@/components/ui/input'

export const quizTypes = ['multichoice', 'truefalse', 'shortanswer', 'essay', 'match', 'ordering'] as const
export type QuizType = typeof quizTypes[number]
export type Difficulty = 'easy' | 'standard' | 'analytical'
export type QuizLanguage = 'en' | 'fa'

export interface QuizOptions {
  count: number
  difficulty: Difficulty
  language: QuizLanguage
  types: QuizType[]
  objective: string
  instructions: string
}

export interface QuizProfile extends Omit<QuizOptions, 'objective' | 'instructions'> {
  enabled: boolean
  maximum: number
  allowedTypes: QuizType[]
}

export const initialQuizProfile: QuizProfile = {
  enabled: true, count: 4, maximum: 12, difficulty: 'standard', language: 'fa',
  types: ['multichoice', 'shortanswer'], allowedTypes: [...quizTypes],
}

export const quizSelect = 'h-9 w-full rounded-md border border-input bg-background px-2 text-sm'

const messages = {
  'en-US': {
    pendingSource: 'This source needs extracted text. Check processing in Details.', linkSource: 'Link this source to a notebook in Details to generate a quiz.',
    generator: 'AI Quiz Generator', settings: 'Quiz settings', profile: 'Profile', choose: 'Choose a Profile',
    profileToggle: 'Use as a quiz Profile', enabled: 'Available to teachers', allowed: 'Allowed question types',
    count: 'Question count', maximum: 'Maximum questions', difficulty: 'Difficulty', language: 'Language', types: 'Question types',
    easy: 'Easy', standard: 'Standard', analytical: 'Analytical', objective: 'Learning objective', instructions: 'Optional instructions',
    generate: 'Generate Quiz', generating: 'Generating quiz…', noProfile: 'No quiz Profiles are available. Ask the site administrator to enable one.',
    invalid: 'Check the number of questions and selected types.', source: 'Prepared source', notebook: 'Notebook',
    changeSource: 'The source or Profile changed. Reopen the source or reload the Profile and try again.',
    failed: 'The quiz action could not finish. Check your entries and try again.', invalidResult: 'Check the settings and answers. The generated questions may need another attempt.',
    drafts: 'Quiz drafts', draft: 'Quiz draft', reviewed: 'Approved', approve: 'Approve draft', approved: 'Approved for publication',
    edit: 'Edit', remove: 'Remove', regenerate: 'Regenerate', save: 'Save question', cancel: 'Cancel',
    question: 'Question', feedback: 'Feedback', rubric: 'Grading rubric', answer: 'Answer', correct: 'Correct',
    true: 'True', false: 'False', matchPrompt: 'Prompt', order: 'Correct order', add: 'Add answer',
    publish: 'Publish to Moodle', title: 'Quiz title', section: 'Course section', category: 'Question Bank category',
    audience: 'Audience', course: 'Everyone in the course', mode: 'Mode', practice: 'Practice', graded: 'Graded',
    minutes: 'Time limit in minutes', attempts: 'Attempts allowed', durationHelp: 'Enter 0 for no limit.',
    opens: 'Opens', closes: 'Closes', show: 'Show in course', after: 'After submission', hiddenFeedback: 'Hide answers and feedback',
    loading: 'Loading…', unavailable: 'A source or destination is no longer available.', stale: 'The draft or its Profile changed. Reload and review it again.',
    published: 'Quiz created in Moodle', openMoodle: 'Open Moodle Quiz', chooseDestination: 'Choose a destination',
    marksAfterSubmission: 'Available marks are shown after submission.', solutionRelease: 'Solution release',
    afterClose: 'After the quiz closes for the learner', retryPublication: 'Retry publication',
    afterAttemptsOrClose: 'After the final attempt or the learner’s deadline',
    gradeVisibilityFailed: 'Moodle could not verify grade visibility. The quiz is still hidden. Review its gradebook settings, then retry.',
    existingGradeVisibility: 'The gradebook visibility differs from the publication settings. Review and confirm any change in Moodle.',
    requiresBank: 'Create a category in a Question Bank you can use in this course.',
    names: { multichoice: 'Multiple choice', truefalse: 'True / false', shortanswer: 'Short answer', essay: 'Essay', match: 'Matching', ordering: 'Ordering' },
  },
  fa: {
    pendingSource: 'متن منبع آماده نیست. وضعیت پردازش را در جزئیات بررسی کنید.', linkSource: 'برای تولید آزمون، در بخش جزئیات منبع را به یک دفترچه پیوند دهید.',
    generator: 'آزمون‌ساز هوش مصنوعی', settings: 'تنظیمات آزمون', profile: 'الگوی آزمون', choose: 'یک الگوی آزمون انتخاب کنید',
    profileToggle: 'استفاده به‌عنوان الگوی آزمون', enabled: 'در دسترس معلمان', allowed: 'انواع مجاز سؤال',
    count: 'تعداد سؤال', maximum: 'حداکثر تعداد سؤال', difficulty: 'سطح دشواری', language: 'زبان سؤال‌ها', types: 'نوع سؤال‌ها',
    easy: 'آسان', standard: 'معمولی', analytical: 'تحلیلی', objective: 'هدف یادگیری', instructions: 'دستورهای تکمیلی (اختیاری)',
    generate: 'تولید آزمون', generating: 'در حال تولید آزمون…', noProfile: 'الگوی آزمونی در دسترس نیست. از مدیر سامانه بخواهید یک الگو فعال کند.',
    invalid: 'تعداد و نوع سؤال‌ها را بررسی کنید.', source: 'منبع آماده', notebook: 'دفترچه',
    changeSource: 'منبع یا الگو تغییر کرده است. آن را دوباره باز کنید و تلاش کنید.',
    failed: 'عملیات آزمون کامل نشد. ورودی‌ها را بررسی و دوباره تلاش کنید.', invalidResult: 'تنظیمات و پاسخ‌ها را بررسی کنید. ممکن است تولید دوباره لازم باشد.',
    drafts: 'پیش‌نویس‌های آزمون', draft: 'پیش‌نویس آزمون', reviewed: 'تأییدشده', approve: 'تأیید پیش‌نویس', approved: 'تأییدشده برای انتشار',
    edit: 'ویرایش', remove: 'حذف', regenerate: 'تولید دوباره', save: 'ذخیرهٔ سؤال', cancel: 'انصراف',
    question: 'سؤال', feedback: 'بازخورد', rubric: 'راهنمای تصحیح', answer: 'پاسخ', correct: 'درست',
    true: 'درست', false: 'نادرست', matchPrompt: 'عبارت', order: 'ترتیب درست', add: 'افزودن پاسخ',
    publish: 'انتشار در مودل', title: 'عنوان آزمون', section: 'بخش درس', category: 'دستهٔ بانک سؤال',
    audience: 'مخاطبان', course: 'همهٔ شرکت‌کنندگان درس', mode: 'حالت', practice: 'تمرینی', graded: 'نمره‌دار',
    minutes: 'زمان مجاز به دقیقه', attempts: 'تعداد تلاش مجاز', durationHelp: 'صفر یعنی بدون محدودیت.',
    opens: 'زمان شروع', closes: 'زمان پایان', show: 'نمایش در درس', after: 'پس از ارسال', hiddenFeedback: 'پنهان‌کردن پاسخ‌ها و بازخورد',
    loading: 'در حال بارگیری…', unavailable: 'منبع یا مقصد دیگر در دسترس نیست.', stale: 'پیش‌نویس یا الگو تغییر کرده است. دوباره بارگیری و بررسی کنید.',
    published: 'آزمون در مودل ساخته شد', openMoodle: 'بازکردن آزمون مودل', chooseDestination: 'انتخاب مقصد',
    marksAfterSubmission: 'نمره‌های موجود پس از ارسال نمایش داده می‌شوند.', solutionRelease: 'زمان نمایش پاسخ‌ها',
    afterClose: 'پس از پایان مهلت آزمون برای دانش‌آموز', retryPublication: 'تلاش دوباره برای انتشار',
    afterAttemptsOrClose: 'پس از آخرین تلاش یا پایان مهلت دانش‌آموز',
    gradeVisibilityFailed: 'مودل نتوانست نمایش نمره را تأیید کند و آزمون هنوز پنهان است. تنظیمات دفتر نمره را بررسی کنید و دوباره تلاش کنید.',
    existingGradeVisibility: 'وضعیت نمایش نمره با تنظیمات انتشار متفاوت است. هر تغییری را در مودل بررسی و تأیید کنید.',
    requiresBank: 'یک دسته در بانک سؤال قابل‌استفادهٔ این درس بسازید.',
    names: { multichoice: 'چندگزینه‌ای', truefalse: 'درست / نادرست', shortanswer: 'پاسخ کوتاه', essay: 'تشریحی', match: 'تطبیقی', ordering: 'ترتیبی' },
  },
  ar: {
    pendingSource: 'نص المصدر غير جاهز. تحقق من المعالجة في التفاصيل.', linkSource: 'اربط المصدر بدفتر ملاحظات في التفاصيل لإنشاء الاختبار.',
    generator: 'إنشاء اختبار بالذكاء الاصطناعي', settings: 'إعدادات الاختبار', profile: 'قالب الاختبار', choose: 'اختر قالب اختبار',
    profileToggle: 'استخدامه قالبًا للاختبار', enabled: 'متاح للمعلّمين', allowed: 'أنواع الأسئلة المسموح بها',
    count: 'عدد الأسئلة', maximum: 'الحد الأقصى للأسئلة', difficulty: 'مستوى الصعوبة', language: 'لغة الأسئلة', types: 'أنواع الأسئلة',
    easy: 'سهل', standard: 'عادي', analytical: 'تحليلي', objective: 'هدف التعلّم', instructions: 'تعليمات إضافية (اختيارية)',
    generate: 'إنشاء الاختبار', generating: 'جارٍ إنشاء الاختبار…', noProfile: 'لا يتوفر قالب اختبار. اطلب من مدير الموقع تفعيل أحد القوالب.',
    invalid: 'تحقّق من عدد الأسئلة وأنواعها.', source: 'المصدر الجاهز', notebook: 'الدفتر',
    changeSource: 'تغيّر المصدر أو القالب. افتح المصدر مجددًا أو أعِد تحميل القالب ثم حاول مرة أخرى.',
    failed: 'تعذّر إكمال عملية الاختبار. راجع مدخلاتك وحاول مرة أخرى.', invalidResult: 'راجع الإعدادات والإجابات. قد تحتاج إلى إنشاء الأسئلة مجددًا.',
    drafts: 'مسودّات الاختبارات', draft: 'مسودّة الاختبار', reviewed: 'معتمد', approve: 'اعتماد المسودّة', approved: 'معتمد للنشر',
    edit: 'تعديل', remove: 'إزالة', regenerate: 'إنشاء مجددًا', save: 'حفظ السؤال', cancel: 'إلغاء',
    question: 'السؤال', feedback: 'التغذية الراجعة', rubric: 'معايير التصحيح', answer: 'الإجابة', correct: 'صحيحة',
    true: 'صحيح', false: 'خطأ', matchPrompt: 'العبارة', order: 'الترتيب الصحيح', add: 'إضافة إجابة',
    publish: 'النشر في مودل', title: 'عنوان الاختبار', section: 'قسم المقرر', category: 'فئة بنك الأسئلة',
    audience: 'المشاركون', course: 'جميع المشاركين في المقرر', mode: 'نوع الاختبار', practice: 'تدريبي', graded: 'بدرجة',
    minutes: 'المدة المسموح بها بالدقائق', attempts: 'المحاولات المسموح بها', durationHelp: 'أدخل صفرًا لترك المدة دون حد.',
    opens: 'وقت البدء', closes: 'وقت الإغلاق', show: 'إظهار في المقرر', after: 'بعد التسليم', hiddenFeedback: 'إخفاء الإجابات والتغذية الراجعة',
    loading: 'جارٍ التحميل…', unavailable: 'أحد المصادر أو الوجهة لم يعد متاحًا.', stale: 'تغيّرت المسودّة أو القالب. أعِد تحميلها وراجعها.',
    published: 'أُنشئ الاختبار في مودل', openMoodle: 'فتح الاختبار في مودل', chooseDestination: 'اختر وجهة',
    marksAfterSubmission: 'تظهر الدرجات المتاحة بعد التسليم.', solutionRelease: 'وقت إظهار الحلول',
    afterClose: 'بعد إغلاق الاختبار للمتعلم', retryPublication: 'إعادة محاولة النشر',
    afterAttemptsOrClose: 'بعد المحاولة الأخيرة أو انتهاء مهلة المتعلّم',
    gradeVisibilityFailed: 'تعذّر على مودل التحقق من ظهور الدرجات. لا يزال الاختبار مخفيًا. راجع إعدادات سجل الدرجات ثم أعد المحاولة.',
    existingGradeVisibility: 'يختلف ظهور الدرجات عن إعدادات النشر. راجع أي تغيير وأكّده في مودل.',
    requiresBank: 'أنشئ فئة في بنك أسئلة يمكنك استخدامه في هذا المقرر.',
    names: { multichoice: 'اختيار من متعدد', truefalse: 'صحيح أو خطأ', shortanswer: 'إجابة قصيرة', essay: 'سؤال مقالي', match: 'مطابقة', ordering: 'ترتيب' },
  },
}

export const moodleQuizLabels = (language?: string) => messages[getWorkspaceLanguage(language)]

export function QuizTypeChoices({ value, allowed = quizTypes, label, text, onChange }: {
  value: QuizType[]; allowed?: readonly QuizType[]; label: string; text: ReturnType<typeof moodleQuizLabels>; onChange: (value: QuizType[]) => void
}) {
  return <fieldset className="space-y-1">
    <legend className="text-sm font-medium">{label}</legend>
    <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
      {allowed.map(type => <label key={type} className="flex items-center gap-2 text-sm">
        <input type="checkbox" checked={value.includes(type)} onChange={event => {
          onChange(event.target.checked ? [...value, type] : value.filter(item => item !== type))
        }} />{text.names[type]}
      </label>)}
    </div>
  </fieldset>
}

export function QuizDefaultsFields({ value, maximum, allowed, text, onChange }: {
  value: Pick<QuizProfile, 'count' | 'difficulty' | 'language' | 'types'>; maximum: number; allowed: QuizType[];
  text: ReturnType<typeof moodleQuizLabels>; onChange: (value: Partial<QuizOptions>) => void
}) {
  return <div className="space-y-3">
    <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
      <label className="grid gap-1 text-sm">{text.count}
        <Input type="number" min={1} max={maximum} value={value.count || ''} onChange={event => onChange({ count: Number(event.target.value) })} />
      </label>
      <label className="grid gap-1 text-sm">{text.difficulty}
        <select aria-label={text.difficulty} className={quizSelect} value={value.difficulty} onChange={event => onChange({ difficulty: event.target.value as Difficulty })}>
          {(['easy', 'standard', 'analytical'] as const).map(item => <option key={item} value={item}>{text[item]}</option>)}
        </select>
      </label>
      <label className="grid gap-1 text-sm">{text.language}
        <select aria-label={text.language} className={quizSelect} value={value.language} onChange={event => onChange({ language: event.target.value as QuizLanguage })}>
          <option value="fa">فارسی</option><option value="en">English</option>
        </select>
      </label>
    </div>
    <QuizTypeChoices allowed={allowed} value={value.types} label={text.types} text={text} onChange={types => onChange({ types })} />
  </div>
}

export function QuizProfileFields({ value, language, onChange }: {
  value?: QuizProfile | null; language?: string; onChange: (value: QuizProfile | null) => void
}) {
  const text = moodleQuizLabels(language)
  return <section className="space-y-3 rounded-md border p-3">
    <label className="flex items-center gap-2 text-sm font-medium">
      <input type="checkbox" checked={!!value} onChange={event => onChange(event.target.checked ? initialQuizProfile : null)} />{text.profileToggle}
    </label>
    {value && <>
      <label className="flex items-center gap-2 text-sm">
        <input type="checkbox" checked={value.enabled} onChange={event => onChange({ ...value, enabled: event.target.checked })} />{text.enabled}
      </label>
      <label className="grid max-w-48 gap-1 text-sm">{text.maximum}
        <Input type="number" min={1} max={20} value={value.maximum || ''} onChange={event => onChange({ ...value, maximum: Number(event.target.value) })} />
      </label>
      <QuizTypeChoices value={value.allowedTypes} label={text.allowed} text={text}
        onChange={allowedTypes => onChange({ ...value, allowedTypes, types: value.types.filter(type => allowedTypes.includes(type)) })} />
      <QuizDefaultsFields value={value} maximum={value.maximum} allowed={value.allowedTypes} text={text}
        onChange={settings => onChange({ ...value, ...settings })} />
    </>}
  </section>
}
