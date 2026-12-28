import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { mount, type VueWrapper } from '@vue/test-utils'
import Dialog from '@/components/Dialog.vue'
import { useDialog } from '@/composables/useDialog'
import { initKeyboardDismiss } from '@/services/keyboardDismiss'

/**
 * The name dialog on a phone, with the app's tap-to-dismiss installed as in App.vue.
 * A tap sends pointerdown and pointerup first and the click only afterwards. A
 * keyboard that closes in between moves the dialog, and Safari drops the click.
 */
describe('Dialog prompt on a touch screen', () => {
  let wrapper: VueWrapper
  let stopKeyboardDismiss: () => void

  beforeEach(() => {
    vi.stubGlobal('visualViewport', Object.assign(new EventTarget(), { height: 300, scale: 1 }))
    document.body.innerHTML = '<div id="app"></div>'
    wrapper = mount(Dialog, { attachTo: document.getElementById('app') as HTMLElement })
    stopKeyboardDismiss = initKeyboardDismiss()
  })

  afterEach(() => {
    useDialog().close()
    stopKeyboardDismiss()
    wrapper.unmount()
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
  })

  function byTestId<T extends HTMLElement>(testid: string): T {
    const el = document.querySelector<T>(`[data-testid="${testid}"]`)
    if (!el) {
      throw new Error(`missing ${testid}`)
    }
    return el
  }

  function touch(el: HTMLElement): void {
    for (const type of ['pointerdown', 'pointerup']) {
      el.dispatchEvent(new PointerEvent(type, { bubbles: true, clientX: 300, clientY: 270 }))
    }
  }

  async function openPrompt(multiline = false): Promise<{
    answer: Promise<string | null>
    field: HTMLInputElement | HTMLTextAreaElement
  }> {
    const answer = useDialog().prompt({ title: 'New project', message: 'Name', multiline })
    await nextTick()
    await nextTick()
    const field = byTestId<HTMLInputElement | HTMLTextAreaElement>('input-dialog-prompt')
    expect(document.activeElement).toBe(field)
    field.value = 'Garden'
    field.dispatchEvent(new Event('input', { bubbles: true }))
    return { answer, field }
  }

  it.each([
    { button: 'btn-dialog-confirm', multiline: false, expected: 'Garden' },
    { button: 'btn-dialog-confirm', multiline: true, expected: 'Garden' },
    { button: 'btn-dialog-cancel', multiline: false, expected: null },
  ])(
    'keeps the keyboard open until $button is clicked (multiline: $multiline)',
    async ({ button, multiline, expected }) => {
      const { answer, field } = await openPrompt(multiline)

      touch(byTestId(button))
      expect(document.activeElement).toBe(field)

      byTestId(button).click()
      await expect(answer).resolves.toBe(expected)
    }
  )

  it.each(['modal-dialog', 'modal-dialog-backdrop'])(
    'still closes the keyboard on a tap on %s',
    async (testid) => {
      const { field } = await openPrompt()

      touch(byTestId(testid))
      expect(document.activeElement).not.toBe(field)
      expect(byTestId<HTMLInputElement>('input-dialog-prompt').value).toBe('Garden')
    }
  )

  // Safari on an iPhone zooms into a field with a font below 16 px. The lines stay
  // 20 px high as on a computer: a taller field pushes the buttons out of the part
  // of the dialog that the open keyboard leaves visible.
  it.each([false, true])(
    'has a 16 px font on 20 px lines on touch (multiline: %s)',
    async (multiline) => {
      const { field } = await openPrompt(multiline)

      expect(field.className.split(' ')).toContain('pointer-coarse:text-base/5')
    }
  )

  // Five lines, a message of three lines and the keyboard do not fit an iPhone. The
  // field gives way, down to two lines, before the buttons leave the visible part.
  it('lets the five-line field shrink before the buttons leave the screen', async () => {
    const { field } = await openPrompt(true)

    expect(byTestId('modal-dialog').className.split(' ')).toEqual(
      expect.arrayContaining(['flex', 'flex-col'])
    )
    expect(field.getAttribute('rows')).toBe('5')
    expect(field.className.split(' ')).toContain('min-h-15')
  })

  it('takes back the scroll behind the keyboard only while a dialog is open', async () => {
    const scrollTo = vi.fn()
    vi.stubGlobal('scrollTo', scrollTo)
    const pageHeight = vi.spyOn(document.documentElement, 'clientHeight', 'get')
    const resizePageTo = (height: number): void => {
      pageHeight.mockReturnValue(height)
      window.visualViewport?.dispatchEvent(new Event('resize'))
    }
    const composer = document.body.appendChild(document.createElement('textarea'))

    resizePageTo(714)
    composer.focus()
    vi.stubGlobal('scrollY', 98)
    resizePageTo(384)
    expect(scrollTo).not.toHaveBeenCalled()

    await openPrompt()
    window.dispatchEvent(new Event('scroll'))
    expect(scrollTo).toHaveBeenCalledExactlyOnceWith(0, 0)
  })
})
