import { afterEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import ModelSelectDropdown from '@/components/ModelSelectDropdown.vue'
import type { AIModel } from '@/types/ai-models'

vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string) => key, locale: { value: 'en' } }),
}))

function perHour(id: number, name: string, amount: number): AIModel {
  return {
    id,
    service: 'Test',
    name,
    tag: 'ANY',
    providerId: name,
    quality: 1,
    rating: 1,
    priceIn: amount,
    priceOut: 0,
    comparablePrice: { amount, unit: 'hour' },
    description: null,
    isSystemModel: false,
    features: [],
  }
}

const groups = [
  {
    label: 'Video',
    capability: 'TEXT2VID',
    models: [perHour(1, 'Clip A', 180), perHour(2, 'Clip B', 252)],
  },
  {
    label: 'Speech',
    capability: 'SOUND2TEXT',
    models: [perHour(3, 'Listen A', 0.1), perHour(4, 'Listen B', 0.111)],
  },
]

describe('ModelSelectDropdown', () => {
  let wrapper: ReturnType<typeof mount> | undefined

  afterEach(() => wrapper?.unmount())

  it('compares the cost of a model with its own group only', async () => {
    wrapper = mount(ModelSelectDropdown, {
      attachTo: document.body,
      props: { modelValue: 3, valueFormat: 'id', groups },
      global: { mocks: { $t: (key: string) => key }, stubs: { Icon: true, ServiceIcon: true } },
    })
    const trigger = wrapper.get('button')
    expect(trigger.text()).toContain('models.costTier.mid')

    await trigger.trigger('click')

    const labels = [...document.querySelectorAll('.dropdown-panel .status-pill')].map((el) =>
      el.textContent?.trim()
    )
    expect(labels).toEqual(Array(4).fill('models.costTier.mid'))
  })
})
