import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import ConfirmDialog from '@/components/ConfirmDialog.vue'

/**
 * Keyboard answers of the prop-driven confirm dialog (file and folder delete).
 * Enter confirms, unless the user has moved focus to a dialog button: then
 * Enter presses that one, so a focused Cancel cancels.
 */
describe('ConfirmDialog keyboard', () => {
  let wrapper: VueWrapper | null = null

  beforeEach(() => {
    document.body.innerHTML = '<div id="app"><button data-testid="opener">Delete</button></div>'
    wrapper = mount(ConfirmDialog, {
      props: { isOpen: true, title: 'Delete File', message: 'Sure?' },
      attachTo: document.getElementById('app') as HTMLElement,
    })
  })

  afterEach(() => {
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

  /** Enter as a browser handles it: a focused button clicks itself unless the key was taken. */
  function pressEnter(target: HTMLElement, repeat = false): KeyboardEvent {
    const event = new KeyboardEvent('keydown', {
      key: 'Enter',
      repeat,
      bubbles: true,
      cancelable: true,
    })
    target.dispatchEvent(event)
    if (!event.defaultPrevented && target instanceof HTMLButtonElement) {
      target.click()
    }
    return event
  }

  it('Enter outside the dialog buttons confirms', () => {
    const opener = byTestId('opener')
    opener.focus()

    expect(pressEnter(opener).defaultPrevented).toBe(true)
    expect(wrapper?.emitted('confirm')).toHaveLength(1)
    expect(wrapper?.emitted('cancel')).toBeUndefined()
  })

  it('Enter on a focused Cancel cancels instead of confirming', () => {
    const cancel = byTestId('btn-confirm-cancel')
    cancel.focus()

    expect(pressEnter(cancel).defaultPrevented).toBe(false)
    expect(wrapper?.emitted('cancel')).toHaveLength(1)
    expect(wrapper?.emitted('confirm')).toBeUndefined()
  })

  it('Enter on the focused confirm button confirms once', () => {
    const accept = byTestId('btn-confirm-accept')
    accept.focus()

    pressEnter(accept)
    expect(wrapper?.emitted('confirm')).toHaveLength(1)
    expect(wrapper?.emitted('cancel')).toBeUndefined()
  })

  it('Escape cancels, even with focus on the confirm button', () => {
    const accept = byTestId('btn-confirm-accept')
    accept.focus()

    accept.dispatchEvent(
      new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true })
    )
    expect(wrapper?.emitted('cancel')).toHaveLength(1)
    expect(wrapper?.emitted('confirm')).toBeUndefined()
  })

  it('a held Enter from the trash button does not confirm', () => {
    // The first press opened the dialog; the auto-repeat presses that follow
    // land on the same, still focused trash button.
    const opener = byTestId('opener')
    opener.focus()

    expect(pressEnter(opener, true).defaultPrevented).toBe(true)
    expect(pressEnter(opener, true).defaultPrevented).toBe(true)
    expect(wrapper?.emitted('confirm')).toBeUndefined()
    expect(wrapper?.emitted('cancel')).toBeUndefined()

    pressEnter(opener)
    expect(wrapper?.emitted('confirm')).toHaveLength(1)
  })

  it('a held Enter on a focused dialog button does not press it again', () => {
    const cancel = byTestId('btn-confirm-cancel')
    cancel.focus()

    expect(pressEnter(cancel, true).defaultPrevented).toBe(true)
    expect(wrapper?.emitted('cancel')).toBeUndefined()
  })

  it('buttons clicked during the close transition emit nothing', async () => {
    // In the browser the panel stays in the DOM while it fades out, and the
    // second click of a double click on Delete reaches it there. Test Utils
    // stubs the Transition, so click the buttons held from before the close.
    const accept = byTestId('btn-confirm-accept')
    const cancel = byTestId('btn-confirm-cancel')
    accept.click()
    await wrapper?.setProps({ isOpen: false })

    accept.click()
    cancel.click()
    expect(wrapper?.emitted('confirm')).toHaveLength(1)
    expect(wrapper?.emitted('cancel')).toBeUndefined()
  })

  it('ignores keys while closed', async () => {
    await wrapper?.setProps({ isOpen: false })
    const opener = byTestId('opener')
    opener.focus()

    expect(pressEnter(opener).defaultPrevented).toBe(false)
    expect(wrapper?.emitted('confirm')).toBeUndefined()
  })
})
