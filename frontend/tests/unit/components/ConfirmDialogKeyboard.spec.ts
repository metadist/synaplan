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
  function pressEnter(target: HTMLElement): KeyboardEvent {
    const event = new KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true })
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

  it('ignores keys while closed', async () => {
    await wrapper?.setProps({ isOpen: false })
    const opener = byTestId('opener')
    opener.focus()

    expect(pressEnter(opener).defaultPrevented).toBe(false)
    expect(wrapper?.emitted('confirm')).toBeUndefined()
  })
})
