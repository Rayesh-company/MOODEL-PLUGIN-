import { cleanup, render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { afterEach, expect, it, vi } from 'vitest'
import { MoodleCourseTools, useMoodleFileReferences } from './MoodleFiles'

vi.mock('@/lib/hooks/use-translation', () => ({ useTranslation: () => ({ language: 'fa' }) }))
vi.mock('@/lib/moodle', () => ({ moodlePrefix: '/moodle-plus/courses/3', moodleCourseId: '3',
  moodleOutputsUrl: '/outputs', moodleFilesUrl: '/files' }))

function Course() {
  const result = useMoodleFileReferences()
  return <MoodleCourseTools result={result} />
}

afterEach(() => { cleanup(); vi.unstubAllGlobals() })

it('offers one student preview per authorized assistant alongside the course files', async () => {
  const previews = [9, 15].map(id => ({ name: 'دستیار ' + id, url: '/mod/mpassistant/preview.php?id=' + id }))
  vi.stubGlobal('fetch', vi.fn(async () => Response.json({ files: [], previews })))
  render(<QueryClientProvider client={new QueryClient()}><Course /></QueryClientProvider>)
  expect(screen.getByRole('button').textContent).toContain('مودل')
  const links = await screen.findAllByRole('link', { name: /پیش‌نمایش دانشجو/ })
  expect(links.map(link => link.getAttribute('href'))).toEqual(previews.map(item => item.url))
})
