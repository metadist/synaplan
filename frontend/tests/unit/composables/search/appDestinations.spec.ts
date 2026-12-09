import { beforeAll, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref, type ComputedRef } from 'vue'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import { settingsRoutes } from '@/router/settingsRoutes'
import { usePageSources, type LocalEntry } from '@/composables/search/pageSources'
import { LocalSearchIndex } from '@/composables/search/localIndex'

const stub = { render: () => h('div') }

vi.mock('@/composables/useNavItems', async () => {
  const { computed, ref } = await import('vue')
  const children = [
    { key: 'apps', path: '/apps', label: 'All apps', group: 'Apps' },
    { key: 'chat-widget', path: '/channels/widgets', label: 'Chat widget', group: 'Apps' },
  ]
  return {
    useNavItems: () => ({
      signedIn: ref(true),
      navItems: computed(() => [
        { key: 'manage', path: '/channels', label: 'Manage', icon: {}, children },
      ]),
    }),
  }
})

// Chat sharing on, so the palette offers the incoming chats.
vi.mock('@/composables/useIamFeature', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/composables/useIamFeature')>()),
  isIamSharingEnabled: () => true,
}))

// Hub stands for an app whose flag is off: the directory does not list it.
vi.mock('@/apps/catalog', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/apps/catalog')>()
  return {
    ...actual,
    availableApps: async () => actual.APPS.filter((app) => app.id !== 'hub'),
  }
})

const isOpen = ref(false)
let entries: ComputedRef<LocalEntry[]>

function mountPalettePages(): void {
  setActivePinia(createPinia())
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      ...settingsRoutes,
      { path: '/', component: stub },
      { path: '/apps', name: 'apps', component: stub, meta: { titleKey: 'pageTitles.apps' } },
      {
        path: '/apps/connected',
        name: 'apps-connected',
        component: stub,
        meta: { titleKey: 'pageTitles.appsConnected' },
      },
      {
        path: '/apps/api/docs',
        name: 'apps-api-docs',
        component: stub,
        meta: { titleKey: 'pageTitles.configApiDocs' },
      },
      {
        path: '/apps/:appId',
        name: 'app-detail',
        component: stub,
        meta: { titleKey: 'pageTitles.appDetail' },
      },
      { path: '/channels/widgets', name: 'channels-widgets', component: stub },
      { path: '/chats', name: 'chats', component: stub, meta: { titleKey: 'pageTitles.allChats' } },
      { path: '/chats/incoming', redirect: '/chats' },
    ],
  })
  const Probe = defineComponent({
    setup() {
      entries = usePageSources(isOpen).entries
      return () => h('div')
    },
  })
  mount(Probe, { global: { plugins: [router] } })
}

const routes = () => entries.value.map((entry) => entry.result.route)

function firstPageHit(query: string): string | undefined {
  const index = new LocalSearchIndex()
  index.rebuild(entries.value.map((entry) => entry.doc))
  return index.search(query)[0]?.id
}

beforeAll(async () => {
  mountPalettePages()
  expect(routes()).not.toContain('/apps/mailbox')
  isOpen.value = true
  await vi.waitFor(() => expect(routes()).toContain('/apps/mailbox'))
})

describe('app pages in the palette', () => {
  it.each([
    ['mailbox', 'page:/apps/mailbox'],
    ['imap', 'page:/apps/mailbox'],
    ['postfach', 'page:/apps/mailbox'],
    ['mcp', 'page:/apps/mcp'],
    ['swagger', 'page:/apps/api/docs'],
    ['openapi', 'page:/apps/api/docs'],
    ['telegram', 'page:/apps/telegram'],
    ['nextcloud', 'page:/apps/nextcloud'],
    ['oauth', 'page:/apps/connected'],
  ])('leads "%s" to its app page', (query, id) => {
    expect(firstPageHit(query)).toBe(id)
  })

  it('names an app as its card does, under Apps', () => {
    const mailbox = entries.value.find((entry) => entry.result.route === '/apps/mailbox')
    expect(mailbox?.result).toMatchObject({ title: 'Mailbox automation', subtitle: 'Apps' })
  })

  it('leaves out an app the directory does not list', () => {
    expect(routes()).not.toContain('/apps/hub')
    expect(firstPageHit('hub')).not.toBe('page:/apps/hub')
  })

  it('keeps one page for an app that is also in the menu', () => {
    expect(routes().filter((route) => route === '/channels/widgets')).toHaveLength(1)
  })
})

describe('a page behind a redirect route', () => {
  it.each(['shared with me', 'mit mir geteilt'])('leads "%s" to the incoming chats', (query) => {
    expect(firstPageHit(query)).toBe('page:/chats/incoming')
  })
})
