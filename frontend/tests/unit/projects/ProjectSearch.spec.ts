import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ProjectSearch from '@/components/projects/ProjectSearch.vue'
import { ApiError } from '@/services/api/httpClient'
import type { ProjectSearchAnswer } from '@/services/api/projectSearchApi'
import { englishI18n } from './fixtures'

const search = vi.hoisted(() => vi.fn())
vi.mock('@/services/api/projectSearchApi', () => ({ projectSearchApi: { search } }))

const part = (text: string, match = false) => ({ text, match })
const message = (id: number) => ({
  id,
  chatId: 5,
  chatTitle: 'Bathroom',
  from: 'me' as const,
  at: '2026-12-01T10:00:00+00:00',
  passage: [part('The '), part('tiles', true), part(` ${id}`)],
})
const answer = (over: Partial<ProjectSearchAnswer> = {}): ProjectSearchAnswer => ({
  success: true,
  chats: [],
  messages: [],
  next: null,
  items: [],
  files: [],
  ...over,
})

function mountSearch() {
  return mount(ProjectSearch, {
    attachTo: document.body,
    props: { projectId: 'p1' },
    global: { plugins: [englishI18n()] },
  })
}
type Search = ReturnType<typeof mountSearch>

const input = (w: Search) => w.get<HTMLInputElement>('[data-testid="input-project-search"]')
const panel = (w: Search) => w.get('[data-testid="panel-project-search"]')
const open = (w: Search) => !(panel(w).attributes('style') ?? '').includes('display: none')

async function type(w: Search, text: string): Promise<void> {
  await input(w).setValue(text)
  await vi.advanceTimersByTimeAsync(300)
  await flushPromises()
}

describe('ProjectSearch', () => {
  let w: Search

  beforeEach(() => {
    vi.useFakeTimers()
    setActivePinia(createPinia())
    search.mockReset()
    search.mockResolvedValue(answer())
    w = mountSearch()
  })
  afterEach(() => {
    w.unmount()
    vi.useRealTimers()
  })

  it('waits for a pause in the typing and asks once', async () => {
    await input(w).setValue('ti')
    await vi.advanceTimersByTimeAsync(100)
    await type(w, 'tiles')

    expect(search).toHaveBeenCalledTimes(1)
    expect(search).toHaveBeenCalledWith('p1', 'tiles')
    expect(w.get('[data-testid="text-project-search-nothing"]').text()).toContain('Nothing found')
  })

  it('shows every kind and opens each where it belongs', async () => {
    search.mockResolvedValue(
      answer({
        chats: [
          { id: 5, title: [part('Tiles', true)] },
          { id: 6, title: [part('New Chat')] },
        ],
        messages: [message(81)],
        items: [
          {
            id: 'i1',
            kind: 'task',
            state: 'proposed',
            title: [part('Order '), part('tiles', true)],
            detail: null,
          },
        ],
        files: [{ id: 7, name: [part('Tiles', true), part('.pdf')] }],
      })
    )
    await type(w, 'tiles')

    expect(w.find('[data-testid="btn-project-search-chat-6"]').exists()).toBe(false)
    const row = w.get('[data-testid="btn-project-search-message-81"]')
    expect(row.text()).toContain('You · Bathroom')
    expect(row.get('mark').text()).toBe('tiles')
    expect(w.get('[data-testid="btn-project-search-item-i1"]').text()).toContain(
      'Task · To confirm'
    )
    expect(w.get('[data-testid="text-project-search-status"]').text()).toBe('4 results')

    await row.trigger('click')
    expect(w.emitted('openChat')).toEqual([[5, 81]])
    expect(open(w)).toBe(false)
    expect(input(w).element.value).toBe('tiles')

    await input(w).trigger('click')
    expect(open(w)).toBe(true)
    await w.get('[data-testid="btn-project-search-item-i1"]').trigger('click')
    await w.get('[data-testid="btn-project-search-file-7"]').trigger('click')
    expect(w.emitted('openItem')).toHaveLength(1)
    expect(w.emitted('openFile')).toEqual([[7]])
  })

  it('never shows the answer to an earlier word', async () => {
    let late: (a: ProjectSearchAnswer) => void = () => undefined
    search.mockReturnValueOnce(new Promise((resolve) => (late = resolve)))
    await type(w, 'tiles')
    search.mockResolvedValueOnce(answer({ messages: [message(2)] }))
    await type(w, 'grout')
    late(answer({ messages: [message(1)] }))
    await flushPromises()

    expect(w.find('[data-testid="btn-project-search-message-2"]').exists()).toBe(true)
    expect(w.find('[data-testid="btn-project-search-message-1"]').exists()).toBe(false)
  })

  it('reads further pages, lists none twice and keeps the list when one fails', async () => {
    search.mockResolvedValueOnce(answer({ messages: [message(2), message(1)], next: 2 }))
    await type(w, 'tiles')
    const more = () => w.get('[data-testid="btn-project-search-more"]')

    search.mockRejectedValueOnce(new Error('offline'))
    await more().trigger('click')
    await flushPromises()
    expect(w.find('[data-testid="text-project-search-more-failed"]').exists()).toBe(true)

    search.mockResolvedValueOnce(answer({ messages: [message(1), message(0)] }))
    await more().trigger('click')
    await flushPromises()
    expect(search).toHaveBeenLastCalledWith('p1', 'tiles', 2)
    expect(w.findAll('[data-testid^="btn-project-search-message-"]')).toHaveLength(3)
    expect(w.find('[data-testid="btn-project-search-more"]').exists()).toBe(false)
  })

  it('starts a long group short and opens it in full', async () => {
    const files = [1, 2, 3, 4, 5].map((id) => ({ id, name: [part(`tiles ${id}`)] }))
    search.mockResolvedValue(answer({ files }))
    await type(w, 'tiles')

    expect(w.findAll('[data-testid^="btn-project-search-file-"]')).toHaveLength(3)
    await w.get('[data-testid="btn-project-search-all-files"]').trigger('click')
    expect(w.findAll('[data-testid^="btn-project-search-file-"]')).toHaveLength(5)
  })

  it('says a failure, and that there were too many searches', async () => {
    search.mockRejectedValueOnce(new Error('offline'))
    await type(w, 'tiles')
    expect(w.get('[role="alert"]').text()).toContain('did not work')

    search.mockRejectedValueOnce(new ApiError(429, 'slow down'))
    await type(w, 'grout')
    expect(w.get('[role="alert"]').text()).toContain('Too many searches')
  })

  it('is used with the keyboard alone', async () => {
    search.mockResolvedValue(answer({ messages: [message(2), message(1)] }))
    await type(w, 'tiles')
    const focused = () => document.activeElement?.getAttribute('data-testid')
    input(w).element.focus()

    await input(w).trigger('keydown', { key: 'ArrowDown' })
    expect(focused()).toBe('btn-project-search-message-2')
    await panel(w).trigger('keydown', { key: 'ArrowDown' })
    await panel(w).trigger('keydown', { key: 'ArrowDown' })
    expect(focused()).toBe('btn-project-search-message-1')
    await panel(w).trigger('keydown', { key: 'ArrowUp' })
    await panel(w).trigger('keydown', { key: 'ArrowUp' })
    expect(focused()).toBe('input-project-search')

    await input(w).trigger('keydown', { key: 'Escape' })
    expect(open(w)).toBe(false)
    expect(input(w).element.value).toBe('tiles')
  })

  it('closes on a click elsewhere and forgets the words in another project', async () => {
    await type(w, 'tiles')
    document.body.dispatchEvent(new Event('pointerdown', { bubbles: true }))
    await flushPromises()
    expect(open(w)).toBe(false)

    await w.setProps({ projectId: 'p2' })
    expect(input(w).element.value).toBe('')
  })
})
