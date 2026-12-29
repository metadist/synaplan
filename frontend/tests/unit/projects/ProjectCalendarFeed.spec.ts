import { beforeEach, describe, expect, it, vi } from 'vitest'
import { DOMWrapper, flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import ProjectCalendarFeed from '@/components/projects/ProjectCalendarFeed.vue'
import { useDialog } from '@/composables/useDialog'
import { useNotification } from '@/composables/useNotification'
import { englishI18n } from './fixtures'

const api = vi.hoisted(() => ({ get: vi.fn(), create: vi.fn(), renew: vi.fn(), remove: vi.fn() }))
vi.mock('@/services/api/projectCalendarFeedApi', () => ({ projectCalendarFeedApi: api }))

const URL = 'https://web.example.com/api/v1/projects/feed/abc.ics'
const feed = (url: string | null = URL, lastReadAt: string | null = null) => ({
  url,
  createdAt: '2026-12-29T09:00:00+00:00',
  lastReadAt,
})
const page = () => new DOMWrapper(document.body)
const part = (name: string) => page().find(`[data-testid="${name}"]`)
const button = (name: string) => part(`btn-project-calendar-feed-${name}`)
const address = () => part('input-project-calendar-feed')
const messages = () => useNotification().notifications.value.map((n) => n.message)

async function press(name: string): Promise<void> {
  await button(name).trigger('click')
  await flushPromises()
}

async function openDialog(): Promise<ReturnType<typeof mount>> {
  const row = mount(ProjectCalendarFeed, {
    props: { projectId: 'p1' },
    global: { plugins: [englishI18n()] },
    attachTo: '#app',
  })
  await row.get('[data-testid="btn-project-calendar-feed"]').trigger('click')
  await flushPromises()
  return row
}

/** Answers the question that lies on top. */
async function answer(yes: boolean): Promise<string> {
  const { dialog } = useDialog()
  const asked = dialog.value.message
  ;(dialog.value.resolve as (value: boolean) => void)(yes)
  await flushPromises()
  return asked
}

describe('the calendar subscription of a project', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.resetAllMocks()
    useNotification().notifications.value = []
    document.body.innerHTML = '<div id="app"></div>'
  })

  it('makes an address only on a click, and says before who can read what', async () => {
    api.get.mockResolvedValue(null)
    api.create.mockResolvedValue(feed())
    await openDialog()

    expect(address().exists()).toBe(false)
    expect(part('text-project-calendar-feed-warning').text()).toContain('details and contacts')
    expect(api.create).not.toHaveBeenCalled()

    await press('create')
    expect(api.create).toHaveBeenCalledWith('p1')
    expect((address().element as HTMLInputElement).value).toBe(URL)
    expect(part('modal-project-calendar-feed').text()).toContain('up to a day')
    expect(part('text-project-calendar-feed-read').text()).toContain('No calendar has read')
  })

  it('copies the address, and says so when the browser refuses', async () => {
    api.get.mockResolvedValue(feed())
    const write = vi.fn().mockResolvedValueOnce(undefined).mockRejectedValueOnce(new Error())
    vi.stubGlobal('navigator', { ...navigator, clipboard: { writeText: write } })
    await openDialog()

    await press('copy')
    expect(write).toHaveBeenCalledWith(URL)
    expect(button('copy').text()).toBe('Copied')
    await press('copy')
    expect(messages()).toEqual(['Could not copy. Select the address and copy it yourself.'])
    vi.unstubAllGlobals()
  })

  it('opens the calendar app, with no link on the page that names the address', async () => {
    api.get.mockResolvedValue(feed())
    const assign = vi.fn()
    vi.stubGlobal('location', { ...window.location, assign })
    await openDialog()

    expect(page().findAll('a[href*="feed"]')).toHaveLength(0)
    await press('open')
    expect(assign).toHaveBeenCalledWith('webcal://web.example.com/api/v1/projects/feed/abc.ics')
    vi.unstubAllGlobals()
  })

  it('renews and switches off only after a yes', async () => {
    api.get.mockResolvedValue(feed())
    api.renew.mockResolvedValue(feed(URL.replace('abc', 'new')))
    api.remove.mockResolvedValue(null)
    await openDialog()

    await press('renew')
    expect(await answer(false)).toContain('stops working at once')
    expect(api.renew).not.toHaveBeenCalled()
    await press('renew')
    await answer(true)
    expect((address().element as HTMLInputElement).value).toContain('new.ics')

    await press('off')
    await answer(true)
    expect(api.remove).toHaveBeenCalledWith('p1')
    expect(address().exists()).toBe(false)
    expect(button('create').exists()).toBe(true)
  })

  it('keeps the address on screen when a change did not work', async () => {
    api.get.mockResolvedValue(feed())
    api.renew.mockRejectedValue(new Error())
    await openDialog()

    await press('renew')
    await answer(true)
    expect((address().element as HTMLInputElement).value).toBe(URL)
    expect(messages()).toEqual(['The address could not be renewed. The old one still works.'])
  })

  it('shows the new address when the server made it and only the answer got lost', async () => {
    const renewed = URL.replace('abc', 'new')
    api.get.mockResolvedValueOnce(feed()).mockResolvedValueOnce(feed(renewed))
    api.renew.mockRejectedValue(new Error())
    await openDialog()

    await press('renew')
    await answer(true)
    expect((address().element as HTMLInputElement).value).toBe(renewed)
    expect(messages()).toEqual(['New address created. The old one no longer works.'])
  })

  it('says when creating or switching off did not work, and leaves things as they were', async () => {
    api.get.mockResolvedValueOnce(null).mockResolvedValueOnce(null).mockResolvedValue(feed())
    api.create.mockRejectedValueOnce(new Error()).mockResolvedValueOnce(feed())
    api.remove.mockRejectedValue(new Error())
    await openDialog()

    await press('create')
    expect(address().exists()).toBe(false)
    await press('create')
    expect(address().exists()).toBe(true)
    await press('off')
    await answer(true)
    expect(address().exists()).toBe(true)
    expect(messages()).toEqual([
      'The address could not be created. Please try again.',
      'The address could not be switched off. It still works.',
    ])
  })

  it('offers a new address where the one there is cannot be shown', async () => {
    api.get.mockResolvedValue(feed(null))
    await openDialog()

    expect(part('text-project-calendar-feed-hidden').text()).toContain('still works')
    expect(button('copy').exists()).toBe(false)
    expect(button('renew').exists()).toBe(true)
  })

  it('can be asked again after it did not load', async () => {
    api.get.mockRejectedValueOnce(new Error()).mockResolvedValueOnce(feed())
    await openDialog()

    expect(button('create').exists()).toBe(false)
    await press('retry')
    expect(address().exists()).toBe(true)
  })

  it('drops an answer that comes after it was closed', async () => {
    let come = (_: unknown) => {}
    api.get.mockReturnValueOnce(new Promise((resolve) => (come = resolve)))
    const row = await openDialog()
    await press('close')
    api.get.mockResolvedValueOnce(null)
    await row.get('[data-testid="btn-project-calendar-feed"]').trigger('click')
    await flushPromises()
    come(feed())
    await flushPromises()

    expect(address().exists()).toBe(false)
    expect(button('create').exists()).toBe(true)
  })
})
