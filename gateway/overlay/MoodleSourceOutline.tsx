'use client'

import { memo, useEffect, useId, useRef, useState, type ReactNode } from 'react'
import { ListTree } from 'lucide-react'
import { MarkdownRenderer } from '@/components/ui/markdown-renderer'
import { getWorkspaceLanguage } from '@/lib/locales'

const labels = {
  'en-US': 'Jump to a topic',
  fa: 'رفتن به موضوع',
  ar: 'الانتقال إلى موضوع',
}

type Entry = { key: number; location: string; text?: string | null }

export function MoodleSourceOutline({ prefix, entries, language }: {
  prefix: string; entries: Entry[]; language?: string
}) {
  const available = entries.filter(entry => entry.text?.trim())
  if (available.length < 2) return null
  const label = labels[getWorkspaceLanguage(language)]
  return <label className="flex min-w-0 items-center gap-2 rounded-lg border bg-muted/40 px-3 text-primary">
    <ListTree size={17} aria-hidden className="shrink-0" />
    <select aria-label={label} value="" className="min-h-11 min-w-0 flex-1 truncate bg-transparent text-sm font-medium"
      onChange={event => {
        const target = document.getElementById(event.target.value)
        if (!target) return
        const details = target.querySelector('details')
        if (details) details.open = true
        target.focus({ preventScroll: true })
        target.scrollIntoView({ block: 'start' })
      }}>
      <option value="" disabled>{label}</option>
      {available.map(({ key, location, text }) => {
        const excerpt = (text || '').trim().replace(/^\[[\d:.–]+\]\s*/, '')
        const lines = excerpt.split(/\r?\n/).map(line => line.trim())
        const topic = lines.find(line => line.length > 3 && /\p{L}/u.test(line)) || excerpt
        return <option className="bg-background text-foreground" key={key} value={prefix + key}>
          {location && location + ' · '}{topic.length > 62 ? topic.slice(0, 60) + '…' : topic}
        </option>
      })}
    </select>
  </label>
}

const pageLabels = { 'en-US': 'Page', fa: 'صفحه', ar: 'الصفحة' }

function readingSections(content: string, locale: keyof typeof labels, lengths?: number[] | null) {
  const entries: Entry[] = []
  if (lengths?.length) {
    let offset = 0
    lengths.forEach((size, index) => {
      if (!size) return
      if (offset) offset += 2
      const location = pageLabels[locale] + ' ' + (index + 1).toLocaleString(locale)
      entries.push({ key: index, location, text: content.slice(offset, offset + size) })
      offset += size
    })
    if (offset === content.length) return entries
    return []
  }
  const paragraphs = content.split(/\n\n(?=\[\d\d:\d\d:\d\d\.\d{3}–)/)
  if (paragraphs.length > 1 && paragraphs.every(part => part.startsWith('['))) {
    return paragraphs.map((part, key) => ({ key, location: part.slice(1, 9), text: part }))
  }
  return []
}

export const MoodleSourceReader = memo(function MoodleSourceReader({ content, lengths, language }: {
  content: string; lengths?: number[] | null; language?: string
}) {
  const prefix = useId()
  const entries = readingSections(content, getWorkspaceLanguage(language), lengths)
  if (entries.length < 2) return <MoodleReading language={language} content={content}>
    <MarkdownRenderer>{content}</MarkdownRenderer>
  </MoodleReading>
  return <div className="min-w-0 space-y-4">
    <MoodleSourceOutline entries={entries} prefix={prefix} language={language} />
    {entries.map(entry => <section key={entry.key} id={prefix + entry.key} tabIndex={-1}
      className="scroll-mt-14 border-t pt-3 focus:border-primary focus:outline-none">
      {lengths && <h3 className="mb-2 text-sm font-medium text-primary">{entry.location}</h3>}
      <p dir="auto" className="whitespace-pre-wrap text-start text-sm leading-7 [overflow-wrap:anywhere]">{entry.text}</p>
    </section>)}
  </div>
})

// Index the headings produced by the Markdown renderer so that fenced code,
// math and custom references keep the renderer's original interpretation.
export function MoodleReading({ children, language, content }: {
  children: ReactNode; language?: string; content: string
}) {
  const article = useRef<HTMLElement>(null)
  const [headings, setHeadings] = useState<string[]>([])
  const label = labels[getWorkspaceLanguage(language)]
  const selector = 'h1, h2, h3'
  useEffect(() => {
    const nodes = article.current?.querySelectorAll(selector)
    setHeadings(Array.from(nodes || [], node => node.textContent || ''))
  }, [content])
  return <div className="mx-auto min-w-0 max-w-prose">
    {headings.length > 1 && <nav aria-label={label} className="mb-5 flex flex-wrap gap-2 border-b pb-4">
      {headings.map((heading, index) => <button key={index} type="button"
        className="max-w-full truncate rounded-lg bg-primary/5 px-3 py-2 text-start text-sm font-medium text-primary hover:bg-primary/10 focus-visible:ring-2 focus-visible:ring-primary"
        onClick={() => {
          const target = article.current?.querySelectorAll<HTMLElement>(selector)[index]
          if (!target) return
          target.tabIndex = -1
          target.focus({ preventScroll: true })
          target.scrollIntoView({ block: 'start' })
        }}>{heading}</button>)}
    </nav>}
    <article ref={article} dir="auto" className="px-1 text-start leading-8 [overflow-wrap:anywhere] [&_h1]:scroll-mt-14 [&_h2]:scroll-mt-14 [&_h3]:scroll-mt-14 [&_h2]:border-s-[3px] [&_h2]:border-teal-600 [&_h2]:ps-3">
      {children}
    </article>
  </div>
}
