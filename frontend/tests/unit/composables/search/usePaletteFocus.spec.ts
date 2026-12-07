import { afterEach, describe, expect, it } from 'vitest'
import { defineComponent, h, nextTick, ref } from 'vue'
import { mount, type VueWrapper } from '@vue/test-utils'
import { usePaletteFocus } from '@/composables/search/usePaletteFocus'

const isOpen = ref(false)
const showUndo = ref(true)

const Host = defineComponent({
  setup() {
    const input = ref<HTMLInputElement | null>(null)
    usePaletteFocus(isOpen, input, () => undefined)
    return () =>
      h('div', [
        h('input', { 'data-testid': 'composer' }),
        h('div', { role: 'dialog' }, [
          h('input', { ref: input, 'data-testid': 'palette' }),
          h('button', { 'data-testid': 'row-control' }),
        ]),
        h('div', { 'data-testid': 'comp-notification-container' }, [
          showUndo.value ? h('button', { 'data-testid': 'undo' }) : null,
        ]),
      ])
  },
})

let wrapper: VueWrapper | null = null

const mountOpen = async () => {
  wrapper = mount(Host, { attachTo: document.body })
  wrapper.get<HTMLInputElement>('[data-testid="composer"]').element.focus()
  isOpen.value = true
  await nextTick()
  await nextTick()
  return wrapper
}

const active = () => (document.activeElement as HTMLElement | null)?.dataset.testid

describe('usePaletteFocus', () => {
  afterEach(() => {
    isOpen.value = false
    showUndo.value = true
    wrapper?.unmount()
    wrapper = null
  })

  it('focuses the field on open and returns focus on close', async () => {
    await mountOpen()
    expect(active()).toBe('palette')

    isOpen.value = false
    await nextTick()
    await nextTick()
    expect(active()).toBe('composer')
  })

  it('pulls focus back when a view behind the palette grabs it', async () => {
    const host = await mountOpen()
    host.get<HTMLInputElement>('[data-testid="composer"]').element.focus()
    expect(active()).toBe('palette')
  })

  it('leaves focus in dialogs and on the Undo toast', async () => {
    const host = await mountOpen()
    host.get<HTMLButtonElement>('[data-testid="row-control"]').element.focus()
    expect(active()).toBe('row-control')
    host.get<HTMLButtonElement>('[data-testid="undo"]').element.focus()
    expect(active()).toBe('undo')
  })

  // Chromium blurs an element that is removed while it has focus; jsdom,
  // like Firefox, does not, so the tests send that focusout themselves.
  const removeFocused = async () => {
    const undo = wrapper!.get<HTMLButtonElement>('[data-testid="undo"]').element
    undo.focus()
    expect(active()).toBe('undo')
    undo.dispatchEvent(new FocusEvent('focusout', { bubbles: true, relatedTarget: null }))
    showUndo.value = false
    await nextTick()
    await new Promise((resolve) => setTimeout(resolve, 0))
  }

  it('brings focus back to the field when the focused element goes away', async () => {
    await mountOpen()
    await removeFocused()
    expect(active()).toBe('palette')
  })

  it('leaves a lost focus alone while a modal sits above the palette', async () => {
    await mountOpen()
    const confirmation = document.createElement('div')
    confirmation.setAttribute('aria-modal', 'true')
    confirmation.style.cssText = 'position: fixed; z-index: 10000'
    document.body.appendChild(confirmation)
    await removeFocused()
    expect(document.activeElement).toBe(document.body)
    confirmation.remove()
  })

  it('keeps a blur of an element that is still there, like a tap that hides the keyboard', async () => {
    const host = await mountOpen()
    const field = host.get<HTMLInputElement>('[data-testid="palette"]').element
    field.blur()
    await new Promise((resolve) => setTimeout(resolve, 0))
    expect(document.activeElement).toBe(document.body)
  })
})
