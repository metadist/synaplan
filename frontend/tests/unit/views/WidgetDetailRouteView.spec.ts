import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'

/**
 * The widget editor loads its widget once, on mount. Picking another widget
 * in Smart Search only changes the route param, so the route view must swap
 * in a fresh editor; otherwise the previous widget stays on screen.
 */

const editorLog = vi.hoisted(() => [] as string[])

vi.mock('@/views/WidgetDetailView.vue', async () => {
  const { defineComponent, h, onMounted, onUnmounted } = await import('vue')
  const { useRoute } = await import('vue-router')
  return {
    default: defineComponent({
      setup() {
        const widgetId = String(useRoute().params.widgetId)
        onMounted(() => editorLog.push(`mount ${widgetId}`))
        onUnmounted(() => editorLog.push(`unmount ${widgetId}`))
        return () => h('div', { 'data-testid': 'editor' }, widgetId)
      },
    }),
  }
})

import WidgetDetailRouteView from '@/views/WidgetDetailRouteView.vue'

async function mountAt(path: string) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/channels/widgets/:widgetId', component: WidgetDetailRouteView },
      { path: '/channels/widgets/:widgetId/chats', component: { template: '<div />' } },
    ],
  })
  await router.push(path)
  await router.isReady()
  const wrapper = mount(RouterView, { global: { plugins: [router] } })
  await flushPromises()
  return { router, wrapper }
}

describe('WidgetDetailRouteView', () => {
  it('opens a fresh editor when another widget is picked', async () => {
    editorLog.length = 0
    const { router, wrapper } = await mountAt('/channels/widgets/wdg_a')

    await router.push('/channels/widgets/wdg_b')
    await flushPromises()

    expect(wrapper.get('[data-testid="editor"]').text()).toBe('wdg_b')
    expect(editorLog).toEqual(['mount wdg_a', 'unmount wdg_a', 'mount wdg_b'])
  })

  it('keeps the editor when only the query changes', async () => {
    editorLog.length = 0
    const { router } = await mountAt('/channels/widgets/wdg_a')

    await router.push('/channels/widgets/wdg_a?tab=knowledge')
    await flushPromises()

    expect(editorLog).toEqual(['mount wdg_a'])
  })

  it('closes the editor once when the widget chats page opens', async () => {
    editorLog.length = 0
    const { router, wrapper } = await mountAt('/channels/widgets/wdg_a')

    await router.push('/channels/widgets/wdg_b/chats')
    await flushPromises()

    expect(wrapper.find('[data-testid="editor"]').exists()).toBe(false)
    expect(editorLog).toEqual(['mount wdg_a', 'unmount wdg_a'])
  })
})
