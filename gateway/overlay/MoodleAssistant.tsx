'use client'

import { useState } from 'react'
import { moodlePrefix } from '@/lib/moodle'
import { Button } from '@/components/ui/button'
import { useNotebooks } from '@/lib/hooks/use-notebooks'
import { getWorkspaceLanguage } from '@/lib/locales'
import { moodleQuizLabels, quizSelect } from './MoodleQuizFields'
import { useMoodleFileReferences } from './MoodleFiles'

const labels = {
  fa: ['ساخت دستیار دانشجو', 'در این درس دسترسی ساخت دستیار فعال نیست.', 'دریافت تنظیمات دستیار…', 'دفترچه‌ها'],
  ar: ['إنشاء مساعد للطلاب', 'إنشاء المساعد غير متاح لحسابك في هذا المقرر.', 'تحميل إعدادات المساعد…', 'الدفاتر'],
  'en-US': ['Create student assistant', 'Assistant creation is unavailable for your account in this course.', 'Loading assistant settings…', 'Notebooks'],
}

export function MoodleAssistant({ books, language }: { books: string[]; language?: string }) {
  const [selected, setSelected] = useState('')
  const book = books.includes(selected) ? selected : books[0]
  const { data: notebooks = [] } = useNotebooks(false, books.length > 1)
  const text = moodleQuizLabels(language)
  const [create, unavailable, loading, browse] = labels[getWorkspaceLanguage(language)]
  if (!book) return <div className="space-y-2">
    <p role="status">{text.linkSource}</p>
    <a className="text-primary underline" href={moodlePrefix + '/notebooks'}>{browse}</a>
  </div>
  return <section className="space-y-3 rounded-xl border p-4">
    {books.length > 1 && <label className="grid gap-1">{text.notebook}
      <select className={quizSelect} value={book} onChange={event => setSelected(event.target.value)}>
        {books.map(id => <option key={id} value={id}>{notebooks.find(n => n.id === id)?.name || id}</option>)}
      </select>
    </label>}
    <AssistantLink key={book} book={book} create={create} unavailable={unavailable} loading={loading} />
  </section>
}

function AssistantLink({ book, create, unavailable, loading }: {
  book: string; create: string; unavailable: string; loading: string
}) {
  const result = useMoodleFileReferences(book)
  if (result.isPending) return <p role="status">{loading}</p>
  const url = result.data?.assistant
  return url ? <Button asChild><a href={url}>{create}</a></Button> : <p role="status">{unavailable}</p>
}
