'use client'

import { type ReactNode, useState } from 'react'
import { BookOpen, Eye, EyeOff, List, Network, Search } from 'lucide-react'
import { useTranslation } from '@/lib/hooks/use-translation'
import { getWorkspaceLanguage } from '@/lib/locales'

const labels = {
  fa: { find: 'جست‌وجو در نقشه', empty: 'موردی پیدا نشد', map: 'نقشهٔ ذهنی', outline: 'نمای متنی', hide: 'پنهان کردن شاخه برای تمرین', reveal: 'نمایش شاخه', evidence: 'متن منبع' },
  ar: { find: 'البحث في الخريطة', empty: 'لا توجد نتائج', map: 'خريطة ذهنية', outline: 'عرض نصي', hide: 'إخفاء الفرع للتدريب', reveal: 'إظهار الفرع', evidence: 'نص المصدر' },
  'en-US': { find: 'Find a concept or excerpt', empty: 'No matching branches', map: 'Mind Map', outline: 'Outline', hide: 'Hide branch for practice', reveal: 'Reveal branch', evidence: 'Source excerpt' },
}

export function mapTitle(id: string, title: string, language?: string) {
  return id === 'transformation:moodle_mind_map' && title === 'Mind Map'
    ? labels[getWorkspaceLanguage(language)].map : title
}

type Point = { id: string; label: string; evidence: string }
type Branch = Point & { children: Point[] }

// The stored text is also the editable, downloadable outline. Reference numbers
// stay with their evidence when the teacher reorders branches in a saved note.
export function parseMindMap(content: string) {
  if (!content.startsWith('# ') || !content.includes('〔')) return null
  const parts = content.trim().replace(/\r\n/g, '\n').split('\n\n')
  if (parts.length !== 3 || parts[0].includes('\n')) return null
  const references = new Map<string, string>()
  for (const line of parts[2].split('\n')) {
    const match = /^〔(\d+)〕 (.+)$/.exec(line)
    if (!match || references.has(match[1])) return null
    references.set(match[1], match[2])
  }
  const branches: Branch[] = []
  for (const line of parts[1].split('\n')) {
    const match = /^(  )?- (.+) 〔(\d+)〕$/.exec(line)
    if (!match) return null
    const [, indent, label, id] = match
    const evidence = references.get(id)
    if (!evidence) return null
    references.delete(id)
    const point = { id, label, evidence }
    if (indent) {
      if (!branches.length) return null
      branches[branches.length - 1].children.push(point)
    } else {
      branches.push({ ...point, children: [] })
    }
  }
  return references.size ? null : { title: parts[0].slice(2), branches }
}

const colors = ['#1556ad', '#08776e', '#7447a8', '#98461d']

function Evidence({ point, caption }: { point: Point; caption: string }) {
  return (
    <details className="min-w-0 text-sm">
      <summary className="flex cursor-pointer items-center justify-between gap-2 rounded-md p-2 text-start hover:bg-muted focus-visible:ring-2 focus-visible:ring-primary">
        <bdi className="[overflow-wrap:anywhere]">{point.label}</bdi>
        <span className="flex shrink-0 items-center gap-1 text-xs text-muted-foreground" title={caption}>
          <BookOpen size={14} aria-hidden /><span className="sr-only">{caption} </span>{point.id}
        </span>
      </summary>
      <p dir="auto" className="mx-2 mb-2 border-s-2 border-blue-300 ps-3 text-start text-sm leading-7 text-muted-foreground [overflow-wrap:anywhere]">{point.evidence}</p>
    </details>
  )
}

function MapBranch({ branch, index, text }: { branch: Branch; index: number; text: typeof labels[keyof typeof labels] }) {
  const [hidden, setHidden] = useState(false)
  const color = colors[index % colors.length]
  return (
    <li className="relative my-3 before:absolute before:top-5 before:-start-5 before:w-5 before:border-t before:border-blue-300">
      <div className="flex items-start gap-1 rounded-lg border border-s-4 bg-background p-1 shadow-sm" style={{ borderInlineStartColor: color }}>
        <div className="min-w-0 flex-1 font-semibold text-foreground">
          {hidden ? <span className="block p-2">•••</span> : <Evidence point={branch} caption={text.evidence} />}
        </div>
        <button type="button" className="rounded-md p-2.5 text-muted-foreground hover:bg-muted"
          aria-label={(hidden ? text.reveal : text.hide) + ' ' + (index + 1)}
          title={hidden ? text.reveal : text.hide} onClick={() => setHidden(!hidden)}>
          {hidden ? <Eye size={16} /> : <EyeOff size={16} />}
        </button>
      </div>
      {!hidden && branch.children.length > 0 && (
        <ul className="ms-5 border-s ps-4" style={{ borderColor: color + '60' }}>
          {branch.children.map(child => (
            <li key={child.id} className="relative mt-1 rounded-md before:absolute before:top-5 before:-start-4 before:w-4 before:border-t" style={{ backgroundColor: color + '09' }}>
              <Evidence point={child} caption={text.evidence} />
            </li>
          ))}
        </ul>
      )}
    </li>
  )
}

export function MoodleMindMap({ content, children }: { content: string; children?: ReactNode }) {
  const { language } = useTranslation()
  const text = labels[getWorkspaceLanguage(language)]
  const [outline, setOutline] = useState(false)
  const [query, setQuery] = useState('')
  const map = parseMindMap(content)
  if (!map) return <>{children}</>
  const search = query.trim().toLowerCase()
  const matches = map.branches.filter(branch => [branch, ...branch.children].some(point =>
    (point.label + ' ' + point.evidence).toLowerCase().includes(search)))
  return (
    <section aria-label={text.map} className="min-w-0 p-1">
      <div className="mb-3 flex items-center justify-between gap-2 text-sm text-muted-foreground">
        <span className="inline-flex items-center gap-2"><Network size={16} />{text.map}</span>
        <button type="button" className="flex items-center gap-1.5 rounded-md border px-3 py-1.5 text-primary hover:bg-muted" onClick={() => setOutline(!outline)}>
          {outline ? <Network size={16} /> : <List size={16} />}{outline ? text.map : text.outline}
        </button>
      </div>
      {outline ? <pre dir="auto" className="whitespace-pre-wrap text-sm leading-7 [overflow-wrap:anywhere]">{content}</pre> : (
        <div dir="auto" className="rounded-xl border bg-muted/40 p-3 sm:p-5">
          <h3 className="w-fit rounded-xl bg-[#154d93] px-5 py-3 text-base font-semibold text-white [overflow-wrap:anywhere]">{map.title}</h3>
          <label className="mt-4 flex items-center gap-2 rounded-lg border bg-background px-3 text-sm text-muted-foreground focus-within:ring-2 focus-within:ring-primary">
            <Search size={16} aria-hidden />
            <input type="search" value={query} placeholder={text.find} aria-label={text.find}
              className="min-w-0 flex-1 bg-transparent py-2.5 text-foreground outline-none" onChange={event => setQuery(event.target.value)} />
          </label>
          {!matches.length && <p role="status" className="pt-4 text-sm text-muted-foreground">{text.empty}</p>}
          <ul className="ms-5 flow-root border-s border-blue-300 ps-5">
            {matches.map(branch => <MapBranch key={branch.id} branch={branch} index={map.branches.indexOf(branch)} text={text} />)}
          </ul>
        </div>
      )}
    </section>
  )
}
