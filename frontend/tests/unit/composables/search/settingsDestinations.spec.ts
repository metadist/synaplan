import { describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import { settingsRoutes } from '@/router/settingsRoutes'
import { usePageSources, type LocalEntry } from '@/composables/search/pageSources'
import { LocalSearchIndex } from '@/composables/search/localIndex'
import { localMatches } from '@/composables/search/useSmartSearch'

vi.mock('@/composables/useNavItems', async () => {
  const { computed, ref } = await import('vue')
  return { useNavItems: () => ({ signedIn: ref(true), navItems: computed(() => []) }) }
})

const stub = { render: () => h('div') }

/** The palette's page entries of a signed-in member, as usePageSources builds them. */
function pageEntries(): LocalEntry[] {
  setActivePinia(createPinia())
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      ...settingsRoutes,
      { path: '/', component: stub },
      { path: '/statistics', component: stub, meta: { titleKey: 'pageTitles.statistics' } },
      { path: '/chats', name: 'chats', component: stub, meta: { titleKey: 'pageTitles.allChats' } },
      { path: '/files/search', component: stub, meta: { titleKey: 'pageTitles.ragSearch' } },
    ],
  })
  let entries: LocalEntry[] = []
  const Probe = defineComponent({
    setup() {
      entries = usePageSources(ref(false)).entries.value
      return () => h('div')
    },
  })
  mount(Probe, { global: { plugins: [router] } })
  return entries
}

const entries = pageEntries()
const index = new LocalSearchIndex()
index.rebuild(entries.map((entry) => entry.doc))
const firstSettingsHit = (query: string) =>
  index.search(query).find((hit) => hit.id.startsWith('page:/settings'))?.id

describe('settings pages in the palette', () => {
  it('keeps Preferences and opens every other section on its own page', () => {
    expect(
      entries.map((entry) => entry.result.route).filter((route) => route?.startsWith('/settings'))
    ).toEqual([
      '/settings',
      '/settings/appearance',
      '/settings/chat',
      '/settings/data',
      '/settings/security',
      '/settings/legal',
    ])
    expect(
      entries.find((entry) => entry.result.route === '/settings/appearance')?.result
    ).toMatchObject({
      title: 'Language & appearance',
      subtitle: 'Account › Preferences',
    })
  })

  it.each([
    ['hell', 'page:/settings/appearance'],
    ['dark', 'page:/settings/appearance'],
    ['sprache', 'page:/settings/appearance'],
    ['password', 'page:/settings/security'],
    ['passwort', 'page:/settings/security'],
    ['e-mail', 'page:/settings'],
  ])('leads "%s" to the page that holds it', (query, id) => {
    expect(firstSettingsHit(query)).toBe(id)
  })

  it.each(['settings', 'preferences', 'einstellungen', 'account', 'konto'])(
    'puts Preferences first for "%s"',
    (query) => {
      expect(index.search(query)[0]?.id).toBe('page:/settings')
    }
  )
})

describe('`#` for a member', () => {
  const settingIds = (text: string) =>
    localMatches(index, entries, 'setting', text).map((result) => result.id)

  it.each([
    ['password', 'page:/settings/security'],
    ['language', 'page:/settings/appearance'],
    ['sprache', 'page:/settings/appearance'],
  ])('finds the own settings page for "%s"', (text, id) => {
    expect(settingIds(text)[0]).toBe(id)
  })

  it('lists every own settings page for a bare # and nothing else', () => {
    expect(settingIds('')).toEqual([
      'page:/settings',
      'page:/settings/appearance',
      'page:/settings/chat',
      'page:/settings/data',
      'page:/settings/security',
      'page:/settings/legal',
    ])
  })

  it('leaves out pages that are not settings', () => {
    expect(localMatches(index, entries, 'all', 'statistics').map((r) => r.id)).toContain(
      'page:/statistics'
    )
    expect(settingIds('statistics')).toEqual([])
  })

  it('finds nothing locally for @, files live on the server', () => {
    expect(localMatches(index, entries, 'file', 'password')).toEqual([])
  })
})
