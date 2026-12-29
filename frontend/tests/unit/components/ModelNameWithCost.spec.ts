import { afterEach, describe, expect, it, vi } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import ModelNameWithCost from '@/components/ModelNameWithCost.vue'
import ModelSelectDropdown from '@/components/ModelSelectDropdown.vue'
import AgainModelMenu from '@/components/chat/AgainModelMenu.vue'
import LiveVoiceDefaults from '@/components/config/LiveVoiceDefaults.vue'
import type { AIModel } from '@/types/ai-models'
import { cutModelNames } from './cutModelNames'

vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string) => key, te: () => false, locale: { value: 'en' } }),
}))

const NAMES = ['whisper-large-v3', 'whisper-large-v3-turbo', 'Claude Fable 5.2 (Vision)']

const models: AIModel[] = NAMES.map((name, index) => ({
  id: index + 1,
  service: 'Test',
  name,
  tag: 'chat',
  providerId: name,
  quality: 1,
  rating: 1,
  priceIn: 1,
  priceOut: 1,
  description: null,
  isSystemModel: false,
  features: [],
}))

const global = {
  mocks: { $t: (key: string) => key },
  stubs: { Icon: true, ServiceIcon: true },
}

let wrapper: VueWrapper | undefined

afterEach(() => {
  wrapper?.unmount()
  wrapper = undefined
})

describe('ModelNameWithCost', () => {
  it('moves the cost label to the next line instead of cutting the name', () => {
    wrapper = mount(ModelNameWithCost, {
      props: { name: NAMES[1], model: models[1], peers: models },
      global,
    })

    expect(wrapper.classes()).toContain('flex-wrap')
    expect(cutModelNames(wrapper.element, [NAMES[1]])).toEqual([])
    expect(wrapper.find('.status-pill').exists()).toBe(true)
  })

  it('shows the text alone while no model is chosen', () => {
    wrapper = mount(ModelNameWithCost, {
      props: { name: '-- Select model --', nameClass: 'txt-model-placeholder' },
      global,
    })

    expect(wrapper.find('.status-pill').exists()).toBe(false)
    expect(wrapper.get('[data-testid="text-model-name"]').classes()).toContain(
      'txt-model-placeholder'
    )
  })
})

describe('model menus show whole names', () => {
  it('"Again with"', () => {
    const options = models.map(({ id, name, service, quality, rating, description }) => ({
      id,
      provider: service,
      model: name,
      label: name,
      quality,
      rating,
      description,
    }))
    wrapper = mount(AgainModelMenu, {
      attachTo: document.body,
      props: { options, selected: options[1], peers: models },
      global,
    })

    expect(cutModelNames(document.body, NAMES)).toEqual([])
    expect(document.querySelectorAll('.status-pill')).toHaveLength(NAMES.length)
  })

  it('the model of a topic or a widget, in the field and in the list', async () => {
    wrapper = mount(ModelSelectDropdown, {
      attachTo: document.body,
      props: {
        modelValue: 2,
        valueFormat: 'id',
        groups: [{ label: 'Chat', capability: 'CHAT', models }],
      },
      global,
    })
    const field = wrapper.get('button')
    expect(cutModelNames(field.element, ['whisper-large-v3-turbo (Test)'])).toEqual([])

    await field.trigger('click')

    expect(cutModelNames(document.querySelector('.dropdown-panel')!, NAMES)).toEqual([])
  })

  it('the live voice model, in the field and in the list', async () => {
    wrapper = mount(LiveVoiceDefaults, {
      attachTo: document.body,
      props: {
        models: models.map(({ id, name, priceIn, priceOut }) => ({
          id,
          name,
          provider: 'openai',
          priceIn,
          priceOut,
          voices: [],
        })),
        modelId: 2,
        voice: '',
        locked: false,
        saving: false,
        dismiss: 0,
      },
      global,
    })
    const field = wrapper.get('[data-testid="select-live-voice-model"]')
    expect(cutModelNames(field.element, [NAMES[1]])).toEqual([])

    await field.trigger('click')

    expect(cutModelNames(wrapper.get('#live-voice-model-menu').element, NAMES)).toEqual([])
  })
})
