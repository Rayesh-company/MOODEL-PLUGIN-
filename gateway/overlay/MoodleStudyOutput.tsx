'use client'

import { type ReactNode, useState } from 'react'
import { BookOpen, Layers, GraduationCap, Lightbulb } from 'lucide-react'
import { Button } from '@/components/ui/button'
import { useTranslation } from '@/lib/hooks/use-translation'
import { getWorkspaceLanguage } from '@/lib/locales'
import { MoodleReading } from './MoodleSourceOutline'
import { mapTitle, MoodleMindMap } from './MoodleMindMap'

const labels = {
  fa: {
    mark: 'برای مرور', marked: 'برای مرور انتخاب شد', retry: 'مرور کارت‌های انتخابی', all: 'همهٔ کارت‌ها',
    hint: 'نمایش راهنما', reflections: 'پرسش‌های تأملی', paper: 'تحلیل مقاله',
    brief: 'خلاصهٔ کوتاه', detailed: 'خلاصهٔ تفصیلی', takeaways: 'خلاصهٔ نکات کلیدی',
    cards: 'فلش‌کارت', guide: 'راهنمای مطالعه', goal: 'هدف یادگیری', recall: 'خودآزمایی',
    evidence: 'شاهد از منبع', show: 'نمایش پاسخ', hide: 'پنهان کردن پاسخ',
    next: 'بعدی', previous: 'قبلی', restart: 'از ابتدا', prompt: 'اول جواب را به یاد بیاورید.',
  },
  ar: {
    mark: 'تحديد للمراجعة', marked: 'محدد للمراجعة', retry: 'مراجعة البطاقات المحددة', all: 'كل البطاقات',
    hint: 'إظهار التلميح', reflections: 'أسئلة للتفكير', paper: 'تحليل البحث',
    brief: 'ملخص موجز', detailed: 'ملخص مفصل', takeaways: 'ملخص أهم النقاط',
    cards: 'بطاقات المراجعة', guide: 'دليل الدراسة', goal: 'هدف التعلم', recall: 'اختبر نفسك',
    evidence: 'مقتطف من المصدر', show: 'إظهار الإجابة', hide: 'إخفاء الإجابة',
    next: 'التالي', previous: 'السابق', restart: 'من البداية', prompt: 'حاول تذكر الإجابة أولاً.',
  },
  'en-US': {
    mark: 'Mark for review', marked: 'Marked for review', retry: 'Review marked cards', all: 'Full deck',
    hint: 'Show hint', reflections: 'Reflection questions', paper: 'Paper analysis',
    brief: 'Summary · Brief', detailed: 'Summary · Detailed', takeaways: 'Summary · Key takeaways',
    cards: 'Flashcards', guide: 'Study Guide', goal: 'Learning goal', recall: 'Check your understanding',
    evidence: 'Source excerpt', show: 'Show answer', hide: 'Hide answer',
    next: 'Next', previous: 'Previous', restart: 'Start over', prompt: 'Try to recall the answer first.',
  },
}
type Labels = typeof labels[keyof typeof labels]

// Saved source insights retain the original title, without a transformation ID.
export function insightTitle(title: string, language?: string) {
  const text = labels[getWorkspaceLanguage(language)]
  if (title === 'Simple Summary') return text.brief
  if (title === 'Dense Summary') return text.detailed
  if (title === 'Key Insights') return text.takeaways
  if (title === 'Reflection Questions') return text.reflections
  if (title === 'Paper Analysis') return text.paper
  if (title === 'Flashcards') return text.cards
  if (title === 'Study Guide') return text.guide
  return title
}

export function studyTitle(id: string, title: string, language?: string) {
  const text = labels[getWorkspaceLanguage(language)]
  if (id === 'transformation:moodle_flashcards' && title === 'Flashcards') return text.cards
  if (id === 'transformation:moodle_study_guide' && title === 'Study Guide') return text.guide
  if (['Simple Summary', 'Dense Summary', 'Key Insights', 'Reflection Questions', 'Paper Analysis'].includes(title)) {
    return insightTitle(title, language)
  }
  return mapTitle(id, title, language)
}

type Item = { heading: string; detail: string; explanation: string; evidence: string }

// The same Markdown is used in saved notes and text exports. If an edit breaks
// the structure, show the original document instead of skipping an item.
export function parseStudy(content: string) {
  if (!content.startsWith('# ') || !content.includes('## 〔')) return null
  const lines = content.trim().replace(/\r\n/g, '\n').split('\n\n')
  if (lines.some(line => !line.trim() || line.includes('\n'))) return null
  const goal = lines[1]?.startsWith('> ') ? lines[1].slice(2) : ''
  const start = goal ? 2 : 1
  if (lines.length <= start || (lines.length - start) % 4) return null
  const items: Item[] = []
  for (let i = start; i < lines.length; i += 4) {
    const heading = /^## 〔\d+〕 (.+)$/.exec(lines[i])?.[1]
    const detail = /^\*\*(.+)\*\*$/.exec(lines[i + (goal ? 3 : 1)])?.[1]
    const explanation = lines[i + (goal ? 1 : 2)]
    const evidence = /^> (.+)$/.exec(lines[i + (goal ? 2 : 3)])?.[1]
    if (!heading || !detail || !evidence) return null
    items.push({ heading, detail, explanation, evidence })
  }
  return { title: lines[0].slice(2), goal, items }
}

export function previewQuestion(content?: string | null) {
  const reflection = parseReflections(content ?? '')
  if (reflection) return reflection.items[0].question
  const study = parseStudy(content ?? '')
  return study && !study.goal ? study.items[0].heading : undefined
}

function Excerpt({ text, item }: { text: Labels; item: Item }) {
  return (
    <details className="text-sm text-muted-foreground">
      <summary className="w-fit cursor-pointer py-2 text-primary">
        <BookOpen size={15} className="mx-1 inline" aria-hidden />{text.evidence}
      </summary>
      <blockquote dir="auto" className="border-s-2 border-teal-500 ps-3 leading-7">{item.evidence}</blockquote>
    </details>
  )
}

function Deck({ items, text, locale }: { items: Item[]; text: Labels; locale: string }) {
  const [index, setIndex] = useState(0)
  const [revealed, setRevealed] = useState(false)
  const [marked, setMarked] = useState<number[]>([])
  const [review, setReview] = useState<number[] | null>(null)
  const size = review?.length ?? items.length
  const current = review?.[index] ?? index
  const card = items[current]
  const last = index + 1 === size
  const flagged = marked.includes(current)
  function move(to: number) {
    setIndex(to)
    setRevealed(false)
  }
  return (
    <div className="rounded-xl border bg-background p-4 shadow-sm sm:p-6">
      <div className="flex items-center gap-3 text-sm text-muted-foreground">
        <progress aria-label={text.cards} value={index + 1} max={size} className="h-1.5 min-w-0 flex-1 accent-teal-600" />
        <bdi dir="ltr">{(index + 1).toLocaleString(locale)} / {size.toLocaleString(locale)}</bdi>
      </div>
      <div aria-live="polite">
        <h4 dir="auto" className="my-6 text-center text-lg font-semibold leading-9">{card.heading}</h4>
        {revealed ? (
          <div className="mb-4 space-y-2 rounded-lg bg-muted/60 p-4 leading-7">
            <p dir="auto" className="font-semibold">{card.detail}</p>
            <p dir="auto" className="text-sm leading-7">{card.explanation}</p>
            <Excerpt text={text} item={card} />
          </div>
        ) : <p className="mb-4 text-center text-sm text-muted-foreground">{text.prompt}</p>}
      </div>
      <div className="flex flex-wrap items-center justify-center gap-2">
        {size > 1 && <Button type="button" variant="outline" disabled={!index} onClick={() => move(index - 1)}>{text.previous}</Button>}
        <Button type="button" aria-expanded={revealed} onClick={() => setRevealed(!revealed)}>{revealed ? text.hide : text.show}</Button>
        {size > 1 && <Button type="button" variant="outline" onClick={() => move(last ? 0 : index + 1)}>{last ? text.restart : text.next}</Button>}
      </div>
      {(revealed || marked.length > 0 || review) && <div className="mt-4 flex flex-wrap justify-center gap-2 border-t pt-4">
        {revealed && <Button type="button" variant="outline" aria-pressed={flagged}
          className="aria-pressed:border-teal-600 aria-pressed:bg-teal-500/10"
          onClick={() => setMarked(flagged ? marked.filter(id => id !== current) : [...marked, current])}>
          {flagged ? text.marked : text.mark}
        </Button>}
        {!!marked.length && <Button type="button" variant="secondary" onClick={() => {
          setReview([...marked].sort((a, b) => a - b))
          move(0)
        }}>{text.retry} ({marked.length.toLocaleString(locale)})</Button>}
        {review && <Button type="button" variant="ghost" onClick={() => { setReview(null); move(0) }}>{text.all}</Button>}
      </div>}
    </div>
  )
}

function parseReflections(content: string) {
  const [title, ...lines] = content.trim().replace(/\r\n/g, '\n').split('\n\n')
  if (!title.startsWith('# ') || !lines.length || lines.length % 3 || lines.length > 15) return null
  const items = []
  for (let i = 0; i < lines.length; i += 3) {
    const marker = '〔' + (i / 3 + 1) + '〕 '
    if (!lines[i].startsWith('## ' + marker) || !lines[i + 1].startsWith('> ') ||
        !lines[i + 2].startsWith(marker)) return null
    items.push({ question: lines[i].slice(3 + marker.length), hint: lines[i + 1].slice(2), evidence: lines[i + 2].slice(marker.length) })
  }
  return { title: title.slice(2), items }
}

export function MoodleStudyOutput({ content, children }: { content: string; children?: ReactNode }) {
  const { language } = useTranslation()
  const locale = getWorkspaceLanguage(language)
  const text = labels[locale]
  const reflection = parseReflections(content)
  if (reflection) return <section className="space-y-4 text-start [overflow-wrap:anywhere]" aria-label={text.reflections}>
    <h3 dir="auto" className="text-xl font-semibold">{reflection.title}</h3>
    <ol className="divide-y">
      {reflection.items.map((item, index) => <li key={index} className="flex items-start gap-3 py-4">
        <span className="grid size-8 shrink-0 place-items-center rounded-full bg-primary/10 text-sm font-semibold text-primary">
          {(index + 1).toLocaleString(locale)}
        </span>
        <div className="min-w-0 flex-1">
          <h4 dir="auto" className="font-medium leading-8">{item.question}</h4>
          <details className="group text-sm">
            <summary className="flex w-fit cursor-pointer items-center gap-2 py-2.5 text-primary">
              <Lightbulb size={16} aria-hidden />{text.hint}
            </summary>
            <p dir="auto" className="rounded-lg bg-muted p-3 leading-7">{item.hint}</p>
            <details className="mt-2 text-muted-foreground">
              <summary className="cursor-pointer py-2">{text.evidence}</summary>
              <blockquote dir="auto" className="border-s-2 border-teal-500 ps-3 leading-7">{item.evidence}</blockquote>
            </details>
          </details>
        </div>
      </li>)}
    </ol>
  </section>
  const study = parseStudy(content)
  if (!study) return <MoodleMindMap content={content}>
    {children && <MoodleReading language={language} content={content}>{children}</MoodleReading>}
  </MoodleMindMap>
  const Icon = study.goal ? GraduationCap : Layers
  return (
    <section aria-label={study.goal ? text.guide : text.cards} className="min-w-0 space-y-4 p-1 text-start [overflow-wrap:anywhere]">
      <h3 className="flex items-center gap-2 font-semibold leading-7">
        <Icon size={20} aria-hidden className="shrink-0 text-teal-600" /><bdi>{study.title}</bdi>
      </h3>
      {study.goal ? (
        <>
          <div className="rounded-lg border-s-4 border-teal-600 bg-muted/60 p-4">
            <div className="mb-1 text-xs font-semibold text-muted-foreground">{text.goal}</div>
            <p dir="auto" className="leading-7">{study.goal}</p>
          </div>
          {study.items.map((item, index) => (
            <article key={index} className="space-y-2 border-t pt-4 text-sm leading-7">
              <h4 className="text-base font-semibold">{(index + 1).toLocaleString(locale)}. <bdi>{item.heading}</bdi></h4>
              <p dir="auto">{item.explanation}</p>
              <Excerpt item={item} text={text} />
              <div className="rounded-lg bg-muted/60 p-3">
                <strong className="text-xs text-muted-foreground">{text.recall}</strong>
                <p dir="auto">{item.detail}</p>
              </div>
            </article>
          ))}
        </>
      ) : <Deck key={content} items={study.items} text={text} locale={locale} />}
    </section>
  )
}
