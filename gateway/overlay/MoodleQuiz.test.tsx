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

it.each(['completed', 'failed', 'running'])('opens %s uploads directly without an intermediate dialog or generation', status => {
  const open = vi.fn()
  const request = vi.fn(async (_url: string, _init?: RequestInit) => Response.json({ outputs: [] }))
  vi.stubGlobal('fetch', request)
  render(<QueryClientProvider client={new QueryClient()}>
    <MoodleTransformations language="en-US" notebook="notebook:book" files={[]} onTransform={open}
      sources={[{ id: 'source:a', title: 'Lesson.mp4', status }]} />
  </QueryClientProvider>)
  fireEvent.click(screen.getByRole('button', { name: 'Transform content' }))
  expect(open).toHaveBeenCalledWith('source:a')
  expect(screen.queryByRole('dialog')).toBeNull()
  expect(screen.queryByRole('link')).toBeNull()
  expect(request.mock.calls.every(([, options]) => !options?.method || options.method === 'GET')).toBe(true)
})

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

it('opens a ready source in Persian and keeps multi-source quizzes available', () => {
  const open = vi.fn()
  vi.stubGlobal('fetch', vi.fn(async () => Response.json({ outputs: [] })))
  render(<QueryClientProvider client={new QueryClient()}>
    <MoodleTransformations language="fa" notebook="notebook:book" files={[]} onTransform={open}
      sources={[{ id: 'source:a', title: 'A', status: 'failed' }, { id: 'source:b', title: 'B', status: 'completed' }]} />
  </QueryClientProvider>)
  fireEvent.click(screen.getByText('تبدیل محتوا'))
  expect(open).toHaveBeenCalledWith('source:b')
  expect(screen.getByText('آزمون‌ساز هوش مصنوعی')).toBeTruthy()
  expect(screen.queryByRole('dialog')).toBeNull()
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
