import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import TemplateGallery from '@/components/assistants/TemplateGallery.vue'
import { agentTemplatesApi, type AgentTemplate } from '@/services/api/agentTemplatesApi'
import enAssistants from '@/i18n/locales/en/assistants.json'

const i18n = createI18n({
  legacy: false,
  locale: 'en',
  messages: { en: enAssistants },
})

function template(overrides: Partial<AgentTemplate> = {}): AgentTemplate {
  return {
    id: 'offer-writer',
    titleKey: 'templates.offerWriter.title',
    summaryKey: 'templates.offerWriter.summary',
    category: 'sales',
    pluginName: null,
    title: null,
    summary: null,
    usedBy: 0,
    installedAgentId: null,
    creates: { assistants: 1, prompts: 0, tasks: 0 },
    requires: [],
    ...overrides,
  } as AgentTemplate
}

const focusForm = vi.fn()

function mountGallery(templates: AgentTemplate[]) {
  vi.spyOn(agentTemplatesApi, 'list').mockResolvedValue({
    peopleCount: null,
    publishReviewRequired: false,
    templates,
  })
  return mount(TemplateGallery, {
    attachTo: document.body,
    global: {
      plugins: [i18n],
      stubs: {
        TemplateDetail: true,
        DescribeAgent: true,
        StartEmptyForm: {
          name: 'StartEmptyForm',
          template: '<div />',
          methods: { focus: focusForm },
        },
        Icon: true,
      },
    },
  })
}

describe('TemplateGallery', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
  })

  it('frames the examples by how they work and titles them by outcome', async () => {
    const wrapper = mountGallery([
      template({ id: 'offer-writer' }),
      template({
        id: 'daily-briefing',
        titleKey: 'templates.dailyBriefing.title',
        summaryKey: 'templates.dailyBriefing.summary',
        category: 'work',
        creates: { assistants: 1, prompts: 0, tasks: 1 },
      }),
    ])
    await flushPromises()

    expect(wrapper.get('[data-testid="heading-template-group-schedule"]').text()).toBe(
      'Runs by itself'
    )
    expect(wrapper.get('[data-testid="heading-template-group-chat"]').text()).toBe(
      'Answers in the chat'
    )
    expect(wrapper.get('[data-testid="card-template-daily-briefing"]').text()).toContain(
      'Your morning briefing, every weekday'
    )
    expect(wrapper.get('[data-testid="card-template-offer-writer"]').text()).toContain(
      'Write an offer from your price list'
    )
    // The scheduled example leads; the empty start stays with the chat group.
    const cards = wrapper.findAll('[data-testid^="card-template-"]')
    expect(cards[0].attributes('data-testid')).toBe('card-template-daily-briefing')
    expect(wrapper.find('[data-testid="card-template-empty"]').exists()).toBe(true)
  })

  it('shows one flat list without group headings when searching', async () => {
    const wrapper = mountGallery([
      template({ id: 'offer-writer' }),
      template({
        id: 'daily-briefing',
        titleKey: 'templates.dailyBriefing.title',
        summaryKey: 'templates.dailyBriefing.summary',
        category: 'work',
        creates: { assistants: 1, prompts: 0, tasks: 1 },
      }),
    ])
    await flushPromises()

    await wrapper.get('[data-testid="input-template-search"]').setValue('offer')
    expect(wrapper.find('[data-testid="heading-template-group-schedule"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="card-template-offer-writer"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="card-template-daily-briefing"]').exists()).toBe(false)
  })

  it('starts with the description, which steps aside for a ready-made one', async () => {
    const wrapper = mountGallery([template({ id: 'offer-writer' })])
    const describeAgent = wrapper.findComponent({ name: 'DescribeAgent' })
    // It is there before the ready-made ones have loaded.
    expect(describeAgent.isVisible()).toBe(true)
    const made = { success: true, agentId: 12, openPoints: [], mail: null }
    describeAgent.vm.$emit('created', made)
    expect(wrapper.emitted('described')).toEqual([[made]])

    await flushPromises()
    await wrapper.get('[data-testid="card-template-offer-writer"]').trigger('click')
    expect(describeAgent.isVisible()).toBe(false)
    wrapper.findComponent({ name: 'TemplateDetail' }).vm.$emit('back')
    await wrapper.vm.$nextTick()
    expect(describeAgent.isVisible()).toBe(true)
    expect(document.activeElement?.getAttribute('data-testid')).toBe('card-template-offer-writer')
  })

  it('starts empty with a short form, also when there is no ready-made one', async () => {
    const wrapper = mountGallery([])
    await flushPromises()
    await wrapper.get('[data-testid="card-template-empty"]').trigger('click')
    const form = wrapper.findComponent({ name: 'StartEmptyForm' })
    expect(wrapper.findComponent({ name: 'DescribeAgent' }).isVisible()).toBe(false)
    const made = { success: true, agentId: 13, openPoints: [], mail: null }
    form.vm.$emit('created', made)
    expect(wrapper.emitted('described')).toEqual([[made]])

    form.vm.$emit('back')
    await wrapper.vm.$nextTick()
    // Hidden with what was typed in it.
    expect(wrapper.findComponent({ name: 'StartEmptyForm' }).isVisible()).toBe(false)
    expect(wrapper.findComponent({ name: 'DescribeAgent' }).isVisible()).toBe(true)
    expect(document.activeElement?.getAttribute('data-testid')).toBe('card-template-empty')

    focusForm.mockClear()
    await wrapper.get('[data-testid="card-template-empty"]').trigger('click')
    await wrapper.vm.$nextTick()
    expect(form.isVisible()).toBe(true)
    expect(focusForm).toHaveBeenCalledOnce()
  })

  it('opens nothing else while an agent is made of the description', async () => {
    const wrapper = mountGallery([template({ id: 'offer-writer' })])
    await flushPromises()
    const describeAgent = wrapper.findComponent({ name: 'DescribeAgent' })
    const cards = ['card-template-empty', 'card-template-offer-writer'].map((id) =>
      wrapper.get<HTMLButtonElement>(`[data-testid="${id}"]`)
    )
    describeAgent.vm.$emit('update:creating', true)
    await wrapper.vm.$nextTick()
    expect(cards.map((card) => card.element.disabled)).toEqual([true, true])
    describeAgent.vm.$emit('update:creating', false)
    await wrapper.vm.$nextTick()
    expect(cards.map((card) => card.element.disabled)).toEqual([false, false])
  })
})
