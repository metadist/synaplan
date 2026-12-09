import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { nextTick } from 'vue'
import { mount, type VueWrapper } from '@vue/test-utils'
import Dialog from '@/components/Dialog.vue'
import { useDialog } from '@/composables/useDialog'

/**
 * Keyboard answers of confirm and choice dialogs. Enter confirms, unless the
 * user has moved focus to another dialog button: then Enter presses that one.
 */
describe('Dialog confirm keyboard', () => {
  let wrapper: VueWrapper | null = null

  beforeEach(() => {
    document.body.innerHTML = '<div id="app"></div>'
    wrapper = mount(Dialog, { attachTo: document.getElementById('app') as HTMLElement })
  })

  afterEach(() => {
    // The dialog state is module-wide; a failed test must not leave it open.
    useDialog().close()
    wrapper?.unmount()
    wrapper = null
  })

  function byTestId(testid: string): HTMLElement {
    const el = document.querySelector<HTMLElement>(`[data-testid="${testid}"]`)
    if (!el) {
      throw new Error(`missing ${testid}`)
    }
    return el
  }

  function press(target: Element, key: string, shiftKey = false, repeat = false): KeyboardEvent {
    const event = new KeyboardEvent('keydown', {
      key,
      shiftKey,
      repeat,
      bubbles: true,
      cancelable: true,
    })
    target.dispatchEvent(event)
    return event
  }

  /** Enter as a browser handles it: a focused button clicks itself unless the key was taken. */
  function pressEnter(target: HTMLElement, repeat = false): KeyboardEvent {
    const event = press(target, 'Enter', false, repeat)
    if (!event.defaultPrevented && target instanceof HTMLButtonElement) {
      target.click()
    }
    return event
  }

  async function opened(): Promise<void> {
    await nextTick()
    await nextTick()
  }

  it('opens on the panel, and Enter there confirms', async () => {
    const pending = useDialog().confirm({ title: 'Delete chat', message: 'Sure?', danger: true })
    await opened()

    const panel = byTestId('modal-dialog')
    expect(document.activeElement).toBe(panel)
    expect(pressEnter(panel).defaultPrevented).toBe(true)
    await expect(pending).resolves.toBe(true)
  })

  it('a held Enter that opened the dialog does not confirm it', async () => {
    let answer: boolean | null = null
    void useDialog()
      .confirm({ title: 'Delete prompt', message: 'Sure?', danger: true })
      .then((value) => {
        answer = value
      })
    await opened()

    // Auto-repeat presses of the key that opened the dialog: on the panel,
    // where focus moved, and on a dialog button the user tabbed to.
    const panel = byTestId('modal-dialog')
    expect(pressEnter(panel, true).defaultPrevented).toBe(true)
    press(panel, 'Tab')
    const cancel = byTestId('btn-dialog-cancel')
    expect(pressEnter(cancel, true).defaultPrevented).toBe(true)
    await opened()
    expect(answer).toBeNull()
    expect(document.querySelector('[data-testid="modal-dialog"]')).not.toBeNull()

    expect(pressEnter(panel).defaultPrevented).toBe(true)
    await opened()
    expect(answer).toBe(true)
  })

  it('Enter on a focused Cancel cancels instead of confirming', async () => {
    const pending = useDialog().confirm({ title: 'Delete chat', message: 'Sure?', danger: true })
    await opened()

    press(byTestId('modal-dialog'), 'Tab')
    const cancel = byTestId('btn-dialog-cancel')
    expect(document.activeElement).toBe(cancel)

    expect(pressEnter(cancel).defaultPrevented).toBe(false)
    await expect(pending).resolves.toBe(false)
    expect(document.querySelector('[data-testid="modal-dialog"]')).toBeNull()
  })

  it('Enter on the focused extra button of a choice picks that button', async () => {
    const pending = useDialog().choose({
      title: 'Unsaved changes',
      message: 'Save first?',
      confirmText: 'Save',
      extraText: 'Discard',
    })
    await opened()

    // Shift+Tab from the panel stays inside the dialog, on its last button.
    press(byTestId('modal-dialog'), 'Tab', true)
    expect(document.activeElement).toBe(byTestId('btn-dialog-confirm'))

    const extra = byTestId('btn-dialog-extra')
    extra.focus()
    expect(pressEnter(extra).defaultPrevented).toBe(false)
    await expect(pending).resolves.toBe('extra')
  })
})
