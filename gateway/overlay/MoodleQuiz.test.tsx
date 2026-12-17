import { render, screen, fireEvent, cleanup } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { afterEach, expect, it, vi } from 'vitest'
import { MoodleQuiz } from './MoodleQuiz'
import { MoodleTransformations } from './MoodleTransformations'
import { initialQuizProfile } from './MoodleQuizFields'

vi.mock('@/lib/hooks/use-notebooks', () => ({ useNotebooks: () => ({ data: [] }) }))
vi.mock('@/lib/api/transformations', () => ({ transformationsApi: { list: async () => [
  { id: 'transformation:quiz', title: 'Standard quiz', quiz_profile: initialQuizProfile },
  { id: 'transformation:moodle_flashcards', title: 'Flashcards' },
] } }))
vi.mock('@/lib/moodle', () => ({ moodlePrefix: '/moodle-plus/courses/3', moodleCourseId: '3',
  moodleOutputsUrl: '/outputs', moodleFilesUrl: '/files' }))
afterEach(() => { cleanup(); vi.unstubAllGlobals() })

it('shows editable settings while an unlinked source is processing without allowing generation', async () => {
  render(<QueryClientProvider client={new QueryClient()}>
    <MoodleQuiz associated={[]} sourceId="source:test" sourceReadyForQuiz={false} language="en-US" />
  </QueryClientProvider>)
  const count = await screen.findByRole('spinbutton')
  expect((count as HTMLInputElement).value).toBe('4')
  fireEvent.change(count, { target: { value: '6' } })
  expect((count as HTMLInputElement).value).toBe('6')
  expect(screen.getByText(/Link this source/)).toBeTruthy()
  expect(screen.getByText(/needs extracted text/)).toBeTruthy()
  expect((screen.getByText('Generate Quiz') as HTMLButtonElement).disabled).toBe(true)
})

it('offers the quiz next to flashcards and only enables generation with a ready selection', async () => {
  vi.stubGlobal('fetch', vi.fn(async () => Response.json({ outputs: [], sesskey: 'session' })))
  render(<QueryClientProvider client={new QueryClient()}>
    <MoodleTransformations language="en-US" notebook="notebook:book"
      files={[{ id: 1, notebook: 'notebook:book', filename: 'lesson.txt', mimetype: 'text/plain', bytes: 42,
        cmid: 1, activity: 'Lesson', kind: 'resource', fileid: 1, path: '/', revision: 'r1' }]}
      sources={[{ id: 'source:a', title: 'Chapter A', status: 'completed' }]} />
  </QueryClientProvider>)
  fireEvent.click(screen.getByRole('button'))
  fireEvent.click(await screen.findByText('AI Quiz Generator'))
  expect(screen.getByText('Flashcards')).toBeTruthy()
  await screen.findByRole('spinbutton')
  const generate = screen.getByText('Generate Quiz') as HTMLButtonElement
  expect(generate.disabled).toBe(true)
  fireEvent.click(screen.getByText('Chapter A'))
  expect(generate.disabled).toBe(false)
  expect(screen.getAllByRole('checkbox')).toHaveLength(8)
})

it('offers the same tools for notebook uploads and opens the authorized Moodle assistant form', async () => {
  const assistant = '/course/modedit.php?add=mpassistant&mpbook=notebook%3Abook'
  vi.stubGlobal('fetch', vi.fn(async () => Response.json({ outputs: [], files: [], assistant, sesskey: 'session' })))
  render(<QueryClientProvider client={new QueryClient()}>
    <MoodleTransformations language="fa" notebook="notebook:book" files={[]}
      sources={[{ id: 'source:a', title: 'Chapter A' }]} />
  </QueryClientProvider>)
  fireEvent.click(screen.getByRole('button'))
  fireEvent.click(await screen.findByText('فلش‌کارت'))
  expect(screen.getByText('Chapter A').closest('a')?.href).toContain('tool=transformation%3Amoodle_flashcards')
  expect(screen.getByText('آزمون‌ساز هوش مصنوعی')).toBeTruthy()
  fireEvent.click(screen.getByText('دستیار دانشجو'))
  expect((await screen.findByRole('link')).getAttribute('href')).toBe(assistant)
  expect(screen.queryByText('تولید')).toBeNull()
})

it('does not invent an assistant link when Moodle withholds the capability', async () => {
  vi.stubGlobal('fetch', vi.fn(async () => Response.json({ outputs: [], files: [], assistant: null })))
  render(<QueryClientProvider client={new QueryClient()}>
    <MoodleTransformations language="en-US" notebook="notebook:book" files={[]} />
  </QueryClientProvider>)
  fireEvent.click(screen.getByRole('button'))
  fireEvent.click(await screen.findByText('Student assistant'))
  expect(await screen.findByText(/Assistant creation is unavailable/)).toBeTruthy()
  expect(screen.queryByRole('link')).toBeNull()
})
