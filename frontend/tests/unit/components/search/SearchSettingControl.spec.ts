import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import SearchSettingControl from '@/components/search/SearchSettingControl.vue'
import type { SettingControl } from '@/composables/search/types'

const toggle = { key: 'FEATURE_X', type: 'toggle', current: 'true' } as unknown as SettingControl
const select = {
  key: 'MODE_X',
  type: 'select',
  current: 'a',
  options: ['a', 'b'],
} as unknown as SettingControl

const mountControl = (control: SettingControl, value: string, saving: boolean) =>
  mount(SearchSettingControl, {
    attachTo: document.body,
    props: {
      control,
      value,
      valueLabel: value,
      name: control.key,
      saving,
      optionLabel: (_key: string, option: string) => option,
    },
  })

describe('SearchSettingControl', () => {
  it('stays focusable while a change is saved, so focus can come back to it', async () => {
    const wrapper = mountControl(toggle, 'true', true)
    const button = wrapper.get<HTMLButtonElement>('[data-testid="btn-smart-search-setting-toggle"]')
    expect(button.attributes('disabled')).toBeUndefined()
    expect(button.attributes('aria-disabled')).toBe('true')
    button.element.focus()
    expect(document.activeElement).toBe(button.element)

    await button.trigger('click')
    expect(wrapper.emitted('change')).toBeUndefined()

    await wrapper.setProps({ saving: false })
    await button.trigger('click')
    expect(wrapper.emitted('change')).toEqual([['false']])
    wrapper.unmount()
  })

  it('keeps the value in force when the select changes during a save', async () => {
    const wrapper = mountControl(select, 'a', true)
    const field = wrapper.get<HTMLSelectElement>('[data-testid="select-smart-search-setting"]')
    expect(field.attributes('disabled')).toBeUndefined()

    await field.setValue('b')
    expect(wrapper.emitted('change')).toBeUndefined()
    expect(field.element.value).toBe('a')

    await wrapper.setProps({ saving: false })
    await field.setValue('b')
    expect(wrapper.emitted('change')).toEqual([['b']])
    wrapper.unmount()
  })

  it('shows the value in force again when the change is not confirmed', async () => {
    const wrapper = mountControl(select, 'a', false)
    const field = wrapper.get<HTMLSelectElement>('[data-testid="select-smart-search-setting"]')

    // The parent asks first; a cancelled confirmation leaves the value prop alone.
    await field.setValue('b')
    expect(wrapper.emitted('change')).toEqual([['b']])
    expect(field.element.value).toBe('a')
    wrapper.unmount()
  })

  it('still follows the value prop after a pick, on a save and on a failed save', async () => {
    const wrapper = mountControl(select, 'a', false)
    const field = wrapper.get<HTMLSelectElement>('[data-testid="select-smart-search-setting"]')

    await field.setValue('b')
    await wrapper.setProps({ value: 'b', saving: true })
    expect(field.element.value).toBe('b')

    // Failed save: the parent puts the old value back.
    await wrapper.setProps({ value: 'a', saving: false })
    expect(field.element.value).toBe('a')
    wrapper.unmount()
  })
})
