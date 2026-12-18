import { afterEach, describe, expect, it } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import ReportContentModal from '@/components/feedback/ReportContentModal.vue'

const mountModal = (props: Record<string, unknown> = {}) =>
  mount(ReportContentModal, {
    props: { isOpen: true, ...props },
    attachTo: document.body,
    global: { stubs: { Teleport: true, Transition: false } },
  })

const pressEscape = () => {
  document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', cancelable: true }))
}

const reasons = (wrapper: ReturnType<typeof mountModal>) =>
  wrapper
    .findAll('[data-testid^="report-reason-"]')
    .map((el) => el.attributes('data-testid')?.replace('report-reason-', ''))

describe('ReportContentModal', () => {
  afterEach(() => {
    document.body.innerHTML = ''
  })

  it('asks about the answer, not a person, for an AI answer', () => {
    const wrapper = mountModal()

    expect(wrapper.text()).toContain('Report this answer')
    expect(reasons(wrapper)).toContain('inaccurate')
    expect(reasons(wrapper)).toContain('harmful_advice')
    expect(reasons(wrapper)).toContain('csae')
    expect(reasons(wrapper)).not.toContain('harassment')
    expect(wrapper.find('[data-testid="input-report-email"]').exists()).toBe(false)
  })

  it('offers the abuse reasons for shared content', () => {
    const wrapper = mountModal({ kind: 'shared_content' })

    expect(wrapper.text()).toContain('Report shared content')
    expect(reasons(wrapper)).toEqual(
      expect.arrayContaining(['harassment', 'spam', 'illegal', 'csae'])
    )
    expect(reasons(wrapper)).not.toContain('inaccurate')
  })

  it('submits only once a reason is picked', async () => {
    const wrapper = mountModal()
    const submit = wrapper.get('[data-testid="btn-report-submit"]')
    expect(submit.attributes('disabled')).toBeDefined()

    await wrapper.get('[data-testid="report-reason-inaccurate"] input').setValue(true)
    await wrapper.get('[data-testid="input-report-details"]').setValue('  Wrong date  ')
    await wrapper.get('form').trigger('submit')

    expect(wrapper.emitted('submit')?.[0]).toEqual([
      { reason: 'inaccurate', details: 'Wrong date', email: '' },
    ])
  })

  it('refuses an invalid address and sends a valid one', async () => {
    const wrapper = mountModal({ kind: 'shared_content', askEmail: true })
    await wrapper.get('[data-testid="report-reason-spam"] input').setValue(true)

    await wrapper.get('[data-testid="input-report-email"]').setValue('not-an-address')
    expect(wrapper.text()).toContain('Enter a valid email address')
    expect(wrapper.get('[data-testid="btn-report-submit"]').attributes('disabled')).toBeDefined()

    await wrapper.get('[data-testid="input-report-email"]').setValue(' visitor@example.com ')
    await wrapper.get('form').trigger('submit')

    expect(wrapper.emitted('submit')?.[0]).toEqual([
      { reason: 'spam', details: '', email: 'visitor@example.com' },
    ])
  })

  it('starts empty each time it opens', async () => {
    const wrapper = mountModal({ askEmail: true, kind: 'shared_content' })
    await wrapper.get('[data-testid="report-reason-spam"] input').setValue(true)
    await wrapper.get('[data-testid="input-report-details"]').setValue('text')

    await wrapper.setProps({ isOpen: false })
    await wrapper.setProps({ isOpen: true })

    expect(
      (wrapper.get('[data-testid="input-report-details"]').element as HTMLTextAreaElement).value
    ).toBe('')
    expect(wrapper.get('[data-testid="btn-report-submit"]').attributes('disabled')).toBeDefined()
  })

  it('closes on Escape, but not while the report is on its way', async () => {
    const wrapper = mountModal()
    pressEscape()
    expect(wrapper.emitted('close')).toHaveLength(1)

    await wrapper.setProps({ isSubmitting: true })
    pressEscape()
    expect(wrapper.emitted('close')).toHaveLength(1)
    wrapper.unmount()
  })

  it('keeps Tab inside the dialog and gives focus back to the opener', async () => {
    const opener = document.createElement('button')
    document.body.appendChild(opener)
    opener.focus()
    const wrapper = mountModal({ isOpen: false })
    await wrapper.setProps({ isOpen: true })

    const close = wrapper.get('button[type="button"]').element as HTMLButtonElement
    const submit = wrapper.get('[data-testid="btn-report-submit"]')
    await wrapper.get('[data-testid="report-reason-other"] input').setValue(true)
    ;(submit.element as HTMLButtonElement).focus()
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Tab', cancelable: true }))
    expect(document.activeElement).toBe(close)

    await wrapper.setProps({ isOpen: false })
    await flushPromises()
    expect(document.activeElement).toBe(opener)
    wrapper.unmount()
  })
})
