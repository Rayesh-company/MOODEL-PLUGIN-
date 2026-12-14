import { fireEvent, render, screen } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MoodlePdfPreparation } from './MoodlePdfPreparation'

vi.mock('@/lib/moodle', () => ({ moodlePrefix: '/test' }))

const file = { id: 2, notebook: 'notebook:book', revision: 'a'.repeat(40), filename: 'درس.pdf',
  bytes: 420, path: '/', activity: 'درس', cmid: 3, fileid: 4, mimetype: 'application/pdf', kind: 'resource' as const }

function preview(onSelect?: (pages: number[]) => void) {
  const pages = [
    { number: 1, status: 'unprocessed', reason: 'ocr-required', text: 'مانند انسان عمل کردن' },
    { number: 2, status: 'unprocessed', reason: 'ocr-required' },
    { number: 3, status: 'readable', text: 'لایه 𝜏', recovered: 1, orderEdits: [[0, 'ال', 'لا']] },
  ]
  vi.stubGlobal('fetch', vi.fn(async () => Response.json({ pages, pageCount: pages.length })))
  render(<QueryClientProvider client={new QueryClient()}>
    <MoodlePdfPreparation file={file} language="fa" sesskey="test" pages={[1]} onSelect={onSelect} />
  </QueryClientProvider>)
}

afterEach(() => vi.unstubAllGlobals())

describe('Moodle PDF preparation', () => {
  it('distinguishes partial text from an unread scan and keeps the selection on retry', async () => {
    const select = vi.fn()
    preview(select)
    const inputs = await screen.findAllByRole('checkbox')
    expect(screen.getByText(/متن ۲ صفحه در دسترس است/)).toBeVisible()
    expect(inputs[0]).toBeChecked()
    expect(inputs[1]).toBeDisabled()
    fireEvent.click(inputs[2])
    expect(select).toHaveBeenCalledWith([1, 3])
    fireEvent.click(screen.getByRole('button', { name: /تلاش دوباره/ }))
    expect(await screen.findAllByRole('checkbox')).toHaveLength(3)
    expect(select).toHaveBeenCalledTimes(1)
  })

  it('selects every page with usable text in one click', async () => {
    const select = vi.fn()
    preview(select)
    fireEvent.click(await screen.findByRole('button', { name: 'انتخاب همهٔ صفحات قابل استفاده' }))
    expect(select).toHaveBeenCalledOnce()
    expect(select).toHaveBeenCalledWith([1, 3])
  })

  it('shows the usable native text and the recorded local changes in the preview', async () => {
    preview()
    fireEvent.click(await screen.findByText(/متن ناقص است/))
    expect(screen.getByText('مانند انسان عمل کردن')).toBeVisible()
    fireEvent.click(screen.getByText('اصلاحات محلی'))
    expect(screen.getByText(/نمادهای بازیابی‌شده/)).toBeVisible()
    expect(screen.getByText('لا')).toBeVisible()
  })
})
