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
})
