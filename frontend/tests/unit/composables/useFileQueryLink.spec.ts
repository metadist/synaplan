import { describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useFileQueryLink } from '@/composables/useFileQueryLink'

/**
 * `/files?file=<id>` opens that file. Files stays mounted when only the query
 * changes, so a Smart Search file hit picked while Files is on screen must
 * open too, not only a fresh page load.
 */

async function mountOnFiles(path: string) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/files', component: { template: '<div />' } }],
  })
  await router.push(path)
  await router.isReady()

  const open = vi.fn()
  let openFromQuery: () => void = () => {}
  const Host = defineComponent({
    setup() {
      openFromQuery = useFileQueryLink(open)
      return () => h('div')
    },
  })
  mount(Host, { global: { plugins: [router] } })
  return { router, open, openFromQuery }
}

describe('useFileQueryLink', () => {
  it('opens the file of the first load and drops the parameter', async () => {
    const { router, open, openFromQuery } = await mountOnFiles('/files?file=42&folder=docs')

    expect(open).not.toHaveBeenCalled()
    openFromQuery()
    await flushPromises()

    expect(open).toHaveBeenCalledWith(42)
    expect(router.currentRoute.value.fullPath).toBe('/files?folder=docs')
  })

  it('opens a file a link names while Files is already on screen', async () => {
    const { router, open } = await mountOnFiles('/files')

    await router.push('/files?file=7')
    await flushPromises()

    expect(open).toHaveBeenCalledTimes(1)
    expect(open).toHaveBeenCalledWith(7)
    expect(router.currentRoute.value.fullPath).toBe('/files')

    await router.push('/files?file=7')
    await flushPromises()

    expect(open).toHaveBeenCalledTimes(2)
  })

  it.each(['abc', '0', '-3', ''])('ignores ?file=%s', async (value) => {
    const { router, open } = await mountOnFiles('/files')

    await router.push({ path: '/files', query: { file: value } })
    await flushPromises()

    expect(open).not.toHaveBeenCalled()
    expect(router.currentRoute.value.query.file).toBe(value)
  })
})
