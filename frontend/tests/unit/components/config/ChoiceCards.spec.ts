import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import ChoiceCards from '@/components/config/ChoiceCards.vue'

const options = ['chat', 'schedule', 'mail'].map((key) => ({
  key,
  icon: 'heroicons:clock',
  name: key,
  summary: `Works by ${key}`,
}))

describe('ChoiceCards', () => {
  it('is one stop for Tab, and the arrows choose', async () => {
    const wrapper = mount(ChoiceCards, {
      props: { name: 'place', label: 'Where', options, modelValue: 'chat' },
      global: { stubs: { Icon: true } },
      attachTo: document.body,
    })
    const card = (key: string) => wrapper.get(`[data-testid="btn-place-${key}"]`)
    const stops = () => options.map(({ key }) => card(key).attributes('tabindex'))
    expect(stops()).toEqual(['0', '-1', '-1'])

    await card('chat').trigger('keydown', { key: 'ArrowUp' })
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['mail'])
    expect(document.activeElement).toBe(card('mail').element)
    await wrapper.setProps({ modelValue: 'mail' })
    expect(stops()).toEqual(['-1', '-1', '0'])

    await card('mail').trigger('keydown', { key: 'ArrowRight' })
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['chat'])
    await card('mail').trigger('keydown', { key: 'Enter' })
    expect(wrapper.emitted('update:modelValue')).toHaveLength(2)
    wrapper.unmount()
  })
})
