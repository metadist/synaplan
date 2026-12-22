import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import ProjectStatusLine from '@/components/projects/ProjectStatusLine.vue'
import { loadNamespaces } from '@/i18n/loader'
import de from '@/i18n/locales/de/chat.json'
import en from '@/i18n/locales/en/chat.json'

vi.mock('@/i18n/loader', () => ({ loadNamespaces: vi.fn(async () => undefined) }))

const TEXT = 'Der Notar kommt [[on:2026-12-28]], die Fliesen warten [[since:2026-12-18]].'

function line(text: string, locale = 'en') {
  return mount(ProjectStatusLine, {
    props: { text, items: [] },
    global: {
      plugins: [createI18n({ legacy: false, locale, messages: { en: { ...en }, de: { ...de } } })],
    },
  })
}

describe('the written status of a project on the page', () => {
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(new Date(2026, 11, 22, 14, 0))
    vi.mocked(loadNamespaces).mockClear()
    return () => vi.useRealTimers()
  })

  it('puts the time words into the language the status is written in, not the page’s', async () => {
    const wrapper = line(`[[lang:de]]${TEXT}`)
    await flushPromises()

    expect(loadNamespaces).toHaveBeenCalledWith('de', ['chat'])
    const status = wrapper.get('[data-testid="text-project-status"]')
    expect(status.text()).toBe(
      'Der Notar kommt am Montag, 28. Dezember, die Fliesen warten seit 4 Tagen.'
    )
    expect(status.attributes('lang')).toBe('de')
  })

  it('loads nothing when the status is in the language of the page', async () => {
    const wrapper = line(`[[lang:de]]${TEXT}`, 'de')
    await flushPromises()

    expect(loadNamespaces).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('am Montag, 28. Dezember')
  })

  it('uses the language of the page for a status that names none or one the app does not speak', async () => {
    for (const text of [TEXT, `[[lang:it]]${TEXT}`]) {
      const wrapper = line(text)
      await flushPromises()

      expect(wrapper.text()).toBe(
        'Der Notar kommt on Monday, December 28, die Fliesen warten for 4 days.'
      )
    }
    expect(loadNamespaces).not.toHaveBeenCalled()
  })

  it('stays in the language of the page when the words of the other cannot be loaded', async () => {
    vi.mocked(loadNamespaces).mockRejectedValueOnce(new Error('offline'))
    const wrapper = line(`[[lang:de]]${TEXT}`)
    await flushPromises()

    expect(wrapper.text()).toContain('on Monday, December 28')
  })
})
