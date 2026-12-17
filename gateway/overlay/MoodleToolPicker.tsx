'use client'

import { AlignLeft, Bot, Check, ClipboardCheck, FileSearch, Layers, Lightbulb, Network, Wand } from 'lucide-react'
import { getWorkspaceLanguage } from '@/lib/locales'
import type { Transformation } from '@/lib/types/transformations'

export const assistantTool = 'moodle-plus-assistant'

const modes = ['Simple Summary', 'Dense Summary', 'Key Insights'] as const
const labels = {
  'en-US': {
    summary: 'Summary', options: 'Summary format',
    modes: ['Brief', 'Detailed', 'Key takeaways'],
    descriptions: ['One short introduction', 'Study notes with examples', 'Findings and their implications'],
    map: ['Mind map', 'Connect ideas and check sources'],
    cards: ['Flashcards', 'Recall and retry missed cards'],
    reflect: ['Reflection questions', 'Explain ideas with optional hints'],
    paper: ['Paper analysis', 'Examine methods, results and limits'],
    assistant: ['Student assistant', 'Select materials and configure access in Moodle'],
    quiz: 'Review and publish an assessment',
  },
  fa: {
    summary: 'خلاصه', options: 'نوع خلاصه',
    modes: ['کوتاه', 'تفصیلی', 'نکات کلیدی'],
    descriptions: ['معرفی موضوع در یک بند', 'درس‌نامه همراه با مثال', 'یافته‌ها و پیامدهای آن‌ها'],
    map: ['نقشهٔ ذهنی', 'ارتباط مفاهیم و بررسی منابع'],
    cards: ['فلش‌کارت', 'یادآوری و مرور کارت‌های دشوار'],
    reflect: ['پرسش‌های تأملی', 'توضیح مفاهیم با راهنمای اختیاری'],
    paper: ['تحلیل مقاله', 'بررسی روش، نتایج و محدودیت‌ها'],
    assistant: ['دستیار دانشجو', 'انتخاب منابع و تنظیم دسترسی در مودل'],
    quiz: 'بازبینی و انتشار آزمون در مودل',
  },
  ar: {
    summary: 'ملخص', options: 'نوع الملخص',
    modes: ['موجز', 'مفصل', 'أهم النقاط'],
    descriptions: ['مقدمة في فقرة قصيرة', 'ملاحظات دراسية مع أمثلة', 'النتائج ودلالاتها'],
    map: ['خريطة ذهنية', 'ربط الأفكار ومراجعة المصادر'],
    cards: ['بطاقات المراجعة', 'التذكر وتكرار البطاقات الصعبة'],
    reflect: ['أسئلة للتفكير', 'شرح الأفكار مع تلميحات اختيارية'],
    paper: ['تحليل البحث', 'دراسة المنهج والنتائج والقيود'],
    assistant: ['مساعد الطلاب', 'اختر المصادر واضبط الوصول في مودل'],
    quiz: 'مراجعة الاختبار ونشره',
  },
}

function summaries(profiles: Transformation[]) {
  return modes.flatMap(mode => profiles.filter(item => item.moodle_kind === mode && !item.quiz_profile))
}

export function importDefaults(profiles: Transformation[]) {
  const preferred = summaries(profiles).find(item => item.apply_default)
  return profiles.filter(item => !item.quiz_profile && item.apply_default &&
    (!modes.some(mode => item.moodle_kind === mode) || item === preferred)).map(item => item.id)
}

interface Props {
  profiles: Transformation[]
  selected: string[]
  onChange: (ids: string[]) => void
  label: string
  language?: string
  multiple?: boolean
  disabled?: boolean
  quiz?: { id: string; title: string }
}

export function MoodleToolPicker({ profiles, selected, onChange, language, label, multiple, disabled, quiz }: Props) {
  const locale = getWorkspaceLanguage(language)
  const text = labels[locale]
  const formats = summaries(profiles)
  const active = formats.find(item => selected.includes(item.id))
  const preferred = active ?? formats.find(item => item.apply_default) ?? formats[0]
  const others = profiles.filter(item => !item.quiz_profile && !formats.includes(item))
  const withoutSummary = selected.filter(id => !formats.some(item => item.id === id))
  function choose(id: string) {
    if (!multiple) return onChange([id])
    onChange(selected.includes(id) ? selected.filter(value => value !== id) : [...selected, id])
  }

  const tools = others.map(item => {
    const custom = [item.title || item.name, item.description]
    if (item.id === 'transformation:moodle_flashcards') return { id: item.id, icon: Layers, copy: item.title === 'Flashcards' ? text.cards : custom }
    if (item.id === 'transformation:moodle_mind_map') return { id: item.id, icon: Network, copy: item.title === 'Mind Map' ? text.map : custom }
    if (item.moodle_kind === 'Reflections') return { id: item.id, icon: Lightbulb, copy: text.reflect }
    if (item.moodle_kind === 'Analyze Paper') return { id: item.id, icon: FileSearch, copy: text.paper }
    return { id: item.id, icon: Wand, copy: custom }
  })
  if (quiz) tools.push({ id: assistantTool, icon: Bot, copy: text.assistant })
  if (quiz) tools.push({ id: quiz.id, icon: ClipboardCheck, copy: [quiz.title, text.quiz] })

  return <fieldset disabled={disabled} dir={locale === 'en-US' ? 'ltr' : 'rtl'} className="min-w-0">
    <legend className="mb-2 text-sm font-medium">{label}</legend>
    {preferred && <div className="mb-2 rounded-xl border bg-background has-aria-pressed:border-primary">
      <button type="button" onClick={() => choose(preferred.id)} aria-pressed={!!active}
        className="flex w-full items-center gap-2.5 rounded-xl p-3 text-start hover:bg-muted/50 focus-visible:ring-2 focus-visible:ring-primary aria-pressed:bg-primary/5">
        <AlignLeft size={18} aria-hidden className="shrink-0 text-primary" />
        <span className="flex min-w-0 flex-1 flex-wrap items-baseline gap-x-3">
          <span className="text-sm font-semibold">{text.summary}</span>
          <span className="text-xs leading-5 text-muted-foreground">
            {text.descriptions[modes.findIndex(mode => mode === preferred.moodle_kind)]}
          </span>
        </span>
        {active && <Check size={16} className="shrink-0 text-primary" aria-hidden />}
      </button>
      {active && formats.length > 1 && <div role="group" aria-label={text.options} className="flex flex-wrap gap-1 rounded-lg bg-muted p-1">
        {formats.map(item => <button key={item.id} type="button" aria-pressed={active === item}
          onClick={() => onChange([...withoutSummary, item.id])}
          className="min-h-10 flex-1 rounded-md px-2 text-sm font-medium text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-primary aria-pressed:bg-background aria-pressed:text-primary aria-pressed:shadow-sm">
          {text.modes[modes.findIndex(mode => mode === item.moodle_kind)]}
        </button>)}
      </div>}
    </div>}
    <div className="grid gap-2 [grid-template-columns:repeat(auto-fit,minmax(min(100%,14rem),1fr))]">
      {tools.map(({ id, copy, icon: Icon }) => {
        const chosen = selected.includes(id)
        return <button type="button" key={id} aria-pressed={chosen} onClick={() => choose(id)}
          className="flex items-start gap-2.5 rounded-xl border bg-background p-3 last:odd:col-span-full text-start transition-colors hover:border-primary/60 focus-visible:ring-2 focus-visible:ring-primary disabled:opacity-60 aria-pressed:border-primary aria-pressed:bg-primary/5">
          <Icon className="mt-0.5 shrink-0 text-primary" size={18} aria-hidden />
          <span className="min-w-0 flex-1 [overflow-wrap:anywhere]">
            <bdi className="block text-sm font-semibold">{copy[0]}</bdi>
            <bdi className="mt-0.5 block text-xs leading-5 text-muted-foreground">{copy[1]}</bdi>
          </span>
          {chosen && <Check size={16} className="shrink-0 text-primary" aria-hidden />}
        </button>
      })}
    </div>
  </fieldset>
}
