import { useState } from 'react'
import { importDefaults, MoodleToolPicker } from './MoodleToolPicker'
import type { Transformation } from '@/lib/types/transformations'
import { fireEvent, render, screen } from '@testing-library/react'
import { describe, expect, it, vi } from 'vitest'
import { MoodleStudyOutput, parseStudy, previewQuestion, studyTitle } from './MoodleStudyOutput'

vi.mock('@/lib/hooks/use-translation', () => ({ useTranslation: () => ({ language: 'fa' }) }))

const cards = [
  '# درس',
  '## 〔1〕 سؤال اول', '**پاسخ اول**', 'توضیح اول', '> ¶ 1 · شاهد اول',
  '## 〔2〕 سؤال دوم', '**پاسخ دوم**', 'توضیح دوم', '> ¶ 2 · شاهد دوم',
].join('\n\n')

describe('Moodle study outputs', () => {
  it('only previews the question and resets the answer after navigation', () => {
    expect(previewQuestion(cards)).toBe('سؤال اول')
    render(<MoodleStudyOutput content={cards} />)
    expect(screen.queryByText('پاسخ اول')).toBeNull()
    expect(screen.queryByText('توضیح اول')).toBeNull()
    expect(screen.queryByText(/شاهد اول/)).toBeNull()
    fireEvent.click(screen.getByRole('button', { name: 'نمایش پاسخ' }))
    expect(screen.getByText('پاسخ اول')).toBeVisible()
    expect(screen.getByText('توضیح اول')).toBeVisible()
    fireEvent.click(screen.getByText('شاهد از منبع'))
    expect(screen.getByText(/شاهد اول/)).toBeVisible()
    fireEvent.click(screen.getByRole('button', { name: 'بعدی' }))
    expect(screen.getByText('سؤال دوم')).toBeVisible()
    expect(screen.queryByText('پاسخ دوم')).toBeNull()
    fireEvent.click(screen.getByRole('button', { name: 'از ابتدا' }))
    expect(screen.getByText('سؤال اول')).toBeVisible()
    expect(screen.queryByText('پاسخ اول')).toBeNull()
  })

  it('shows the learning goal and self-check in a guide with Windows line endings', () => {
    const guide = ['# درس', '> هدف', '## 〔1〕 مفهوم', 'توضیح', '> ¶ 1 · شاهد', '**پرسش**'].join('\r\n\r\n')
    expect(previewQuestion(guide)).toBeUndefined()
    render(<MoodleStudyOutput content={guide} />)
    for (const label of ['هدف', 'مفهوم', 'توضیح', 'پرسش']) {
      expect(screen.getByText(label)).toBeVisible()
    }
  })

  it('keeps edited content available if the structure is incomplete', () => {
    const edited = cards.replace('> ¶ 2 · شاهد دوم', '')
    expect(parseStudy(edited)).toBeNull()
    render(<MoodleStudyOutput content={edited}>Original text</MoodleStudyOutput>)
    expect(screen.getByText('Original text')).toBeVisible()
  })

  it('preserves custom titles while localizing the defaults', () => {
    expect(studyTitle('transformation:moodle_flashcards', 'Flashcards', 'fa')).toBe('فلش‌کارت')
    expect(studyTitle('transformation:moodle_study_guide', 'Study Guide', 'ar')).toBe('دليل الدراسة')
    expect(studyTitle('transformation:custom', 'Study Guide', 'fa')).toBe('Study Guide')
    expect(studyTitle('transformation:moodle_flashcards', 'Review', 'fa')).toBe('Review')
  })
})

describe('Classroom tools', () => {
  it('switches one summary mode without clearing the other import choices', () => {
    const profiles = ['Dense Summary', 'Simple Summary', 'Key Insights', 'Reflections'].map(name => ({
      name, id: name, title: name, moodle_kind: name, apply_default: true,
      prompt: '', description: '', model_id: null, created: '', updated: '',
    } satisfies Transformation))
    function Import() {
      const [selected, setSelected] = useState(importDefaults(profiles))
      return <>
        <MoodleToolPicker label="Tools" language="en-US" profiles={profiles} multiple selected={selected} onChange={setSelected} />
        <output>{selected.join(',')}</output>
      </>
    }
    render(<Import />)
    expect(screen.getByRole('status')).toHaveTextContent('Simple Summary,Reflections')
    fireEvent.click(screen.getByRole('button', { name: 'Detailed' }))
    expect(screen.getByRole('status')).toHaveTextContent('Reflections,Dense Summary')
    fireEvent.click(screen.getByRole('button', { name: 'Key takeaways' }))
    expect(screen.getByRole('status')).toHaveTextContent('Reflections,Key Insights')
  })

  it('reviews a marked subset and restores original order', () => {
    render(<MoodleStudyOutput content={cards} />)
    fireEvent.click(screen.getByText('بعدی'))
    fireEvent.click(screen.getByText('نمایش پاسخ'))
    fireEvent.click(screen.getByText('برای مرور'))
    fireEvent.click(screen.getByText(/مرور کارت‌های انتخابی/))
    expect(screen.getByRole('progressbar')).toHaveAttribute('max', '1')
    expect(screen.getByText('سؤال دوم')).toBeVisible()
    expect(screen.queryByText('پاسخ دوم')).toBeNull()
    fireEvent.click(screen.getByText('همهٔ کارت‌ها'))
    expect(screen.getByText('سؤال اول')).toBeVisible()
  })

  it('keeps reflection hints and evidence behind separate disclosures', () => {
    render(<MoodleStudyOutput content={'# درس\n\n## 〔1〕 چرا؟\n\n> مقایسه کنید\n\n〔1〕 Page 3 · source'} />)
    expect(screen.getByText('مقایسه کنید')).not.toBeVisible()
    fireEvent.click(screen.getByText('نمایش راهنما'))
    expect(screen.getByText('مقایسه کنید')).toBeVisible()
    expect(screen.getByText(/Page 3/)).not.toBeVisible()
  })
})
