import { describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick, ref } from 'vue'
import { mount } from '@vue/test-utils'
import { useEscapeKey } from '@/composables/useEscapeKey'

const escape = () =>
  new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true })

describe('useEscapeKey', () => {
  it('closes its layer and tells the layers further out that the key was taken', async () => {
    const close = vi.fn()
    const open = ref(true)
    const wrapper = mount(
      defineComponent({
        setup() {
          useEscapeKey(close, open)
          return () => h('div')
        },
      })
    )
    await nextTick()
    const outer = vi.fn((event: KeyboardEvent) => event.defaultPrevented)
    window.addEventListener('keydown', outer)

    document.body.dispatchEvent(escape())

    expect(close).toHaveBeenCalledTimes(1)
    expect(outer).toHaveReturnedWith(true)

    open.value = false
    await nextTick()
    document.body.dispatchEvent(escape())

    expect(close).toHaveBeenCalledTimes(1)
    expect(outer).toHaveLastReturnedWith(false)
    window.removeEventListener('keydown', outer)
    wrapper.unmount()
  })
})
