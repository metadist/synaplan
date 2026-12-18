import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { nextTick } from 'vue'
import { mount, type VueWrapper } from '@vue/test-utils'
import Dialog from '@/components/Dialog.vue'
import { useDialog } from '@/composables/useDialog'

/**
 * A confirm dialog with a box to tick: confirm stays disabled, and Enter
 * does nothing, until the box is ticked. Cancel answers no.
 */
describe('Dialog with a box to tick', () => {
  let wrapper: VueWrapper | null = null

  beforeEach(() => {
    document.body.innerHTML = '<div id="app"></div>'
    wrapper = mount(Dialog, { attachTo: document.getElementById('app') as HTMLElement })
  })

  afterEach(() => {
    useDialog().close()
    wrapper?.unmount()
    wrapper = null
  })

  function byTestId<T extends HTMLElement = HTMLElement>(testid: string): T {
    const el = document.querySelector<T>(`[data-testid="${testid}"]`)
    if (!el) throw new Error(`missing ${testid}`)
    return el
  }

  /** Opens the dialog; the answer is wrapped, so awaiting the opening does not wait for it. */
  async function open(): Promise<{ answer: Promise<boolean> }> {
    const answer = useDialog().confirm({
      title: 'Change level',
      message: 'Sure?',
      notice: 'The next sign-in may overwrite this change.',
      acknowledge: 'I understand. Change it anyway.',
    })
    await nextTick()
    await nextTick()
    return { answer }
  }

  it('keeps confirm disabled until the box is ticked', async () => {
    const { answer } = await open()

    expect(byTestId('dialog-notice').textContent).toContain('may overwrite')
    const confirm = byTestId<HTMLButtonElement>('btn-dialog-confirm')
    expect(confirm.disabled).toBe(true)

    const panel = byTestId('modal-dialog')
    panel.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    confirm.click()
    await nextTick()
    expect(byTestId('modal-dialog')).toBeTruthy()

    const box = byTestId<HTMLInputElement>('checkbox-dialog-acknowledge')
    box.click()
    await nextTick()
    expect(confirm.disabled).toBe(false)

    confirm.click()
    await expect(answer).resolves.toBe(true)
  })

  it('names the notice from the box, so a screen reader reads what is acknowledged', async () => {
    await open()

    const describedBy = byTestId('checkbox-dialog-acknowledge').getAttribute('aria-describedby')
    expect(describedBy).toBeTruthy()
    expect(document.getElementById(describedBy as string)).toBe(byTestId('dialog-notice'))
  })

  it('points at no notice when the dialog has none', async () => {
    void useDialog().confirm({
      title: 'Change level',
      message: 'Sure?',
      acknowledge: 'I understand. Change it anyway.',
    })
    await nextTick()
    await nextTick()

    expect(document.querySelector('[data-testid="dialog-notice"]')).toBeNull()
    expect(byTestId('checkbox-dialog-acknowledge').hasAttribute('aria-describedby')).toBe(false)
  })

  it('answers no on cancel, ticked or not', async () => {
    const { answer } = await open()

    byTestId<HTMLInputElement>('checkbox-dialog-acknowledge').click()
    await nextTick()
    byTestId('btn-dialog-cancel').click()

    await expect(answer).resolves.toBe(false)
  })

  it('asks again with the box empty', async () => {
    const first = await open()
    byTestId<HTMLInputElement>('checkbox-dialog-acknowledge').click()
    await nextTick()
    byTestId('btn-dialog-confirm').click()
    await first.answer

    await open()
    expect(byTestId<HTMLInputElement>('checkbox-dialog-acknowledge').checked).toBe(false)
    expect(byTestId<HTMLButtonElement>('btn-dialog-confirm').disabled).toBe(true)
  })

  it('shows no box on a plain confirm', async () => {
    void useDialog().confirm({ title: 'Delete chat', message: 'Sure?' })
    await nextTick()
    await nextTick()

    expect(document.querySelector('[data-testid="dialog-acknowledge"]')).toBeNull()
    expect(byTestId<HTMLButtonElement>('btn-dialog-confirm').disabled).toBe(false)
  })
})
