/**
 * One number of the reload settings as a dropdown: it offers the given
 * values only, hands the choice back as a number, and says so while a
 * number is needed and none is chosen.
 */
import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import BillingReloadSelect from '@/components/billing/BillingReloadSelect.vue'

const OPTIONS = [
  { value: 10, label: '€10' },
  { value: 20, label: '€20' },
]

function mountSelect(props: Record<string, unknown> = {}) {
  return mount(BillingReloadSelect, {
    props: {
      label: 'Add this much',
      modelValue: 10,
      options: OPTIONS,
      testId: 'select-reload-amount',
      ...props,
    } as never,
  })
}

describe('BillingReloadSelect', () => {
  it('names the field and offers the given values, the stored one chosen', () => {
    const wrapper = mountSelect()
    const select = wrapper.get('[data-testid="select-reload-amount"]')

    expect(wrapper.get('label').text()).toContain('Add this much')
    expect(select.findAll('option').map((option) => option.text())).toEqual(['€10', '€20'])
    expect((select.element as HTMLSelectElement).value).toBe('10')
  })

  it('hands the choice back as a number', async () => {
    const wrapper = mountSelect()

    await wrapper.get('select').setValue('20')

    expect(wrapper.emitted('update:modelValue')).toEqual([[20]])
  })

  it('shows a line that cannot be picked while no number is chosen', () => {
    const wrapper = mountSelect({ modelValue: null, placeholder: 'Choose…' })
    const first = wrapper.get('option')

    expect(first.text()).toBe('Choose…')
    expect(first.attributes('disabled')).toBeDefined()
    expect((wrapper.get('select').element as HTMLSelectElement).value).toBe('')
  })

  it('points to the text that says what is missing, only while it is missing', async () => {
    const wrapper = mountSelect({ modelValue: null, invalid: true, describedBy: 'reload-error' })
    const select = wrapper.get('select')

    expect(select.attributes('aria-invalid')).toBe('true')
    expect(select.attributes('aria-describedby')).toBe('reload-error')

    await wrapper.setProps({ invalid: false })

    expect(select.attributes('aria-describedby')).toBeUndefined()
  })

  it('can be locked while a call runs', () => {
    const wrapper = mountSelect({ disabled: true })

    expect(wrapper.get('select').attributes('disabled')).toBeDefined()
  })
})
