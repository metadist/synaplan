import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'

const plugins: { name: string; displayName?: string; description?: string }[] = []

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({
    get plugins() {
      return plugins
    },
    apiBaseUrl: '',
    init: vi.fn().mockResolvedValue(undefined),
  }),
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ user: { id: 1 } }),
}))

vi.mock('@/services/api/authedFetch', () => ({
  authedFetch: vi.fn(),
}))

const importPluginEntry = vi.fn()
vi.mock('@/services/pluginEntry', () => ({
  importPluginEntry: (url: string) => importPluginEntry(url),
}))

import PluginView from '@/views/PluginView.vue'

async function mountView(pluginName: string) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/plugins/:pluginName', component: PluginView }],
  })
  await router.push(`/plugins/${pluginName}`)
  await router.isReady()
  const wrapper = mount(PluginView, {
    global: {
      plugins: [router],
      stubs: {
        MainLayout: { template: '<div><slot /></div>' },
        PageHeader: { props: ['title', 'subtitle'], template: '<h1>{{ title }}</h1>' },
      },
    },
  })
  await flushPromises()
  return wrapper
}

describe('PluginView', () => {
  beforeEach(() => {
    plugins.length = 0
    importPluginEntry.mockReset()
    importPluginEntry.mockRejectedValue(new Error('no module'))
    vi.spyOn(console, 'error').mockImplementation(() => {})
  })

  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('titles the page with the name the plugin declares', async () => {
    plugins.push({ name: 'synascriber', displayName: 'Meeting notes' })

    const wrapper = await mountView('synascriber')

    expect(wrapper.get('[data-testid="section-header"]').text()).toBe('Meeting notes')
  })

  it('says in one sentence that the page could not be loaded', async () => {
    plugins.push({ name: 'broken' })

    const wrapper = await mountView('broken')

    await vi.waitFor(() =>
      expect(wrapper.text()).toContain('This plugin could not be loaded. Reload the page.')
    )
    expect(wrapper.text()).not.toContain('Failed to load plugin')
  })

  it('says a plugin the person does not have is not found', async () => {
    const wrapper = await mountView('missing')

    expect(wrapper.get('[data-testid="section-header"]').text()).toBe('Plugin')
    expect(wrapper.text()).toContain('Plugin not found or not enabled for your account')
  })

  it('mounts the plugin again with its Admin view, then its Apps view, on one page', async () => {
    plugins.push({ name: 'synascriber', displayName: 'Meeting notes' })
    vi.spyOn(console, 'warn').mockImplementation(() => {})
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new Error('no locale')))
    const mountPlugin = vi.fn()
    importPluginEntry.mockResolvedValue({ default: { mount: mountPlugin } })

    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/plugins/:pluginName', component: PluginView },
        {
          path: '/admin/plugins/:pluginName',
          component: PluginView,
          meta: { requiresAdmin: true },
        },
      ],
    })
    await router.push('/plugins/synascriber')
    await router.isReady()
    mount(PluginView, {
      global: {
        plugins: [router],
        stubs: {
          MainLayout: { template: '<div><slot /></div>' },
          PageHeader: { props: ['title', 'subtitle'], template: '<h1>{{ title }}</h1>' },
        },
      },
    })
    const lastView = () => mountPlugin.mock.calls.at(-1)?.[1].view

    await vi.waitFor(() => expect(lastView()).toBe('user'))
    await router.push('/admin/plugins/synascriber')
    await vi.waitFor(() => expect(lastView()).toBe('admin'))
    await router.push('/plugins/synascriber')
    await vi.waitFor(() => expect(lastView()).toBe('user'))
    expect(mountPlugin).toHaveBeenCalledTimes(3)

    // The plugin's in-app link moves the router; an address off this app does not.
    const ctx = mountPlugin.mock.calls.at(-1)?.[1] as { navigate: (path: string) => void }
    ctx.navigate('/admin/plugins/synascriber')
    await vi.waitFor(() =>
      expect(router.currentRoute.value.path).toBe('/admin/plugins/synascriber')
    )
    ctx.navigate('//elsewhere.example/admin')
    await flushPromises()
    expect(router.currentRoute.value.path).toBe('/admin/plugins/synascriber')
    vi.unstubAllGlobals()
  })
})
