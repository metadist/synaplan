import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { defineComponent, h, ref } from 'vue'
import { useControlBarFit, type ControlBarModelButton } from '@/composables/useControlBarFit'

let resized: () => void = () => {}
const watched = new Set<Element>()

/** A row whose room is set by the test: `cut` is what the model button answers. */
const mountRow = (options: { enabled?: boolean } = {}) => {
  const room = { overflow: 0, cut: (): boolean => false }
  const wrapper = mount(
    defineComponent({
      setup() {
        const bar = ref<HTMLElement | null>(null)
        const model = ref<ControlBarModelButton | null>(null)
        const setBar = (el: unknown): void => {
          const row = el as HTMLElement | null
          if (row && row !== bar.value) {
            Object.defineProperty(row, 'scrollWidth', { get: () => 400 + room.overflow })
            Object.defineProperty(row, 'clientWidth', { get: () => 400 })
          }
          bar.value = row
        }
        const setModel = (el: unknown): void => {
          if (model.value?.$el === el) return
          model.value = el ? { $el: el as Element, isCut: () => room.cut() } : null
        }
        const fit = useControlBarFit(bar, model, () => options.enabled ?? true)
        return { ...fit, setBar, setModel }
      },
      render() {
        return h('div', { ref: this.setBar }, [
          this.hideToolsSummary ? null : h('i', 'tools'),
          h('div', { id: 'group' }, [
            h('button', { ref: this.setModel }, this.collapseModelName ? '' : 'name'),
          ]),
        ])
      },
    })
  )
  return { wrapper, room }
}

describe('useControlBarFit', () => {
  beforeEach(() => {
    watched.clear()
    vi.stubGlobal(
      'ResizeObserver',
      class {
        constructor(callback: () => void) {
          resized = callback
        }
        observe(element: Element) {
          // The browser reports an element again when it is observed again: an endless loop.
          expect(watched.has(element)).toBe(false)
          watched.add(element)
        }
        disconnect() {
          watched.clear()
        }
      }
    )
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('shows everything where there is room', async () => {
    const { wrapper } = mountRow()
    await flushPromises()

    expect(wrapper.vm.hideToolsSummary).toBe(false)
    expect(wrapper.vm.collapseModelName).toBe(false)
  })

  it('gives the summary away first when only the model button is squeezed', async () => {
    const { wrapper, room } = mountRow()
    room.cut = () => wrapper.find('i').exists()
    resized()
    await flushPromises()

    expect(wrapper.vm.hideToolsSummary).toBe(true)
    expect(wrapper.vm.collapseModelName).toBe(false)
  })

  it('collapses the name when the button stays squeezed, and brings both back with the room', async () => {
    const { wrapper, room } = mountRow()
    room.cut = () => true
    resized()
    await flushPromises()
    expect(wrapper.vm.collapseModelName).toBe(true)

    room.cut = () => false
    resized()
    await flushPromises()
    expect(wrapper.vm.hideToolsSummary).toBe(false)
    expect(wrapper.vm.collapseModelName).toBe(false)
  })

  it('still reacts to a row that overflows as a whole', async () => {
    const { wrapper, room } = mountRow()
    room.overflow = 20
    resized()
    await flushPromises()

    expect(wrapper.vm.collapseModelName).toBe(true)
  })

  it('watches the row and everything beside the model button, and stops with the composer', async () => {
    const { wrapper } = mountRow()
    await flushPromises()
    const group = wrapper.get('#group').element
    expect([...watched]).toEqual([wrapper.element, group, wrapper.get('button').element])

    const project = group.appendChild(document.createElement('span'))
    resized()
    expect(watched).toContain(project)
    expect(watched.size).toBe(4)

    wrapper.unmount()
    expect(watched.size).toBe(0)
  })

  it('leaves the row of a guest alone', async () => {
    const { wrapper, room } = mountRow({ enabled: false })
    room.cut = () => true
    resized()
    await flushPromises()

    expect(wrapper.vm.collapseModelName).toBe(false)
  })
})
