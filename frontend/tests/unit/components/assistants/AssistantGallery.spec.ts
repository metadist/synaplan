import { describe, expect, it, beforeEach, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import AssistantGallery from '@/components/assistants/AssistantGallery.vue'
import { useAgentsStore } from '@/stores/agents'
import type { GalleryCard } from '@/services/api/agentsApi'
import { asI18nSchema, loadAllMessages } from '@/i18n/loadAllMessages'

const en = loadAllMessages('en')

vi.mock('@/services/api/agentsApi', () => ({
  agentsApi: {
    gallery: vi.fn(),
    get: vi.fn(),
    create: vi.fn(),
    update: vi.fn(),
    clone: vi.fn(),
    remove: vi.fn(),
    list: vi.fn(),
  },
  agentFieldPath: () => null,
}))

const card: GalleryCard = {
  id: 7,
  slug: 'contract-review',
  name: 'Contract review',
  description: 'Reviews NDAs',
  icon: '',
  status: 'draft',
  origin: 'mine',
  ownerName: 'Ada',
  version: null,
  updatedAt: 1,
  starterPrompts: ['Review this NDA'],
  summary: { key: 'assistants.cardSummary.draft', params: {} },
}

function mountGallery() {
  setActivePinia(createPinia())
  const store = useAgentsStore()
  const i18n = createI18n({ legacy: false, locale: 'en', messages: { en: asI18nSchema(en) } })
  const wrapper = mount(AssistantGallery, {
    global: {
      plugins: [i18n],
      stubs: { Icon: true },
    },
  })
  return { wrapper, store }
}

describe('AssistantGallery', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
  })

  it('shows the empty state and Create agent', () => {
    const { wrapper } = mountGallery()

    expect(wrapper.get('[data-testid="state-gallery-empty"]').text()).toContain(
      'You have not created an agent yet.'
    )
    expect(wrapper.get('[data-testid="btn-create-assistant"]').text()).toBe('Create agent')
  })

  it('says a draft is not active yet', async () => {
    const { wrapper, store } = mountGallery()
    store.gallery = [card]
    await wrapper.vm.$nextTick()

    expect(wrapper.get('[data-testid="text-assistant-card-summary"]').text()).toBe(
      'Not active yet.'
    )
  })

  it.each([
    ['paused', 'mine', 'Paused. It does not run until it is resumed.'],
    ['archived', 'archived', 'Archived. It does not run.'],
  ])('says that a card with status %s does not run', async (status, list, sentence) => {
    const { wrapper, store } = mountGallery()
    store.gallery = [
      { ...card, status, summary: { key: `assistants.cardSummary.${status}`, params: {} } },
    ]
    await wrapper.vm.$nextTick()
    await wrapper.get(`[data-testid="chip-gallery-${list}"]`).trigger('click')

    expect(wrapper.get('[data-testid="text-assistant-card-summary"]').text()).toBe(sentence)
  })

  it('says when a published agent runs, what it reads and where the result goes', async () => {
    const { wrapper, store } = mountGallery()
    store.gallery = [
      {
        ...card,
        status: 'published',
        summary: {
          key: 'assistants.cardSummary.sentence',
          params: {
            when: 'daily',
            at: '07:00',
            tz: 'Europe/Berlin',
            reads: 'mailbox',
            saves: 'email',
          },
        },
      },
    ]
    await wrapper.vm.$nextTick()

    expect(wrapper.get('[data-testid="text-assistant-card-summary"]').text()).toBe(
      'Runs every day at 07:00 (Europe/Berlin). Reads the connected mailbox and delivers an email to you.'
    )
  })

  it.each([
    ['onDay', 'friday', 'every Friday at 16:00 (Europe/Berlin)'],
    ['monthly', '15', 'every month on day 15 at 16:00 (Europe/Berlin)'],
  ])('says the day of a schedule: %s', async (when, day, words) => {
    const { wrapper, store } = mountGallery()
    store.gallery = [
      {
        ...card,
        status: 'published',
        summary: {
          key: 'assistants.cardSummary.sentence',
          params: { when, day, at: '16:00', tz: 'Europe/Berlin', reads: 'knowledge' },
        },
      },
    ]
    await wrapper.vm.$nextTick()

    expect(wrapper.get('[data-testid="text-assistant-card-summary"]').text()).toContain(words)
  })

  it.each([
    ['off', 'Its saved task is off.'],
    ['paused_auto', 'Its saved task was paused automatically.'],
  ])('says it when its saved task is %s', async (task, reason) => {
    const { wrapper, store } = mountGallery()
    store.gallery = [
      {
        ...card,
        status: 'published',
        summary: {
          key: 'assistants.cardSummary.sentence',
          params: { when: 'chat', reads: 'knowledge', saves: 'reply', task },
        },
      },
    ]
    await wrapper.vm.$nextTick()

    expect(wrapper.get('[data-testid="text-assistant-card-summary"]').text()).toBe(
      `Runs when you start a chat. Reads its knowledge and delivers a reply in the chat. ${reason}`
    )
  })

  it('emits start-chat with the card id', async () => {
    const { wrapper, store } = mountGallery()
    store.gallery = [card]
    await wrapper.vm.$nextTick()

    await wrapper.get('[data-testid="btn-assistant-start-chat"]').trigger('click')
    expect(wrapper.emitted('start-chat')).toEqual([[7]])
  })

  it('emits delete for an assistant you own', async () => {
    const { wrapper, store } = mountGallery()
    store.gallery = [card]
    await wrapper.vm.$nextTick()

    await wrapper.get('[data-testid="btn-assistant-delete"]').trigger('click')
    expect(wrapper.emitted('delete')).toEqual([[7]])
  })

  it('hides archived cards on Mine and shows them on Archived', async () => {
    const { wrapper, store } = mountGallery()
    store.gallery = [{ ...card, status: 'archived' }]
    await wrapper.vm.$nextTick()
    expect(wrapper.find('[data-testid="list-assistant-cards"]').exists()).toBe(false)

    await wrapper.get('[data-testid="chip-gallery-archived"]').trigger('click')
    expect(wrapper.get('[data-testid="badge-card-archived"]').text()).toContain('Archived')
  })

  it('counts each chip and hides empty ones except Mine', async () => {
    const { wrapper, store } = mountGallery()
    store.gallery = [
      card,
      { ...card, id: 8, slug: 'shared-one', origin: 'shared' },
      { ...card, id: 9, slug: 'old', status: 'archived' },
    ]
    await wrapper.vm.$nextTick()

    expect(wrapper.get('[data-testid="count-gallery-mine"]').text()).toBe('1')
    expect(wrapper.get('[data-testid="count-gallery-shared"]').text()).toBe('1')
    expect(wrapper.get('[data-testid="count-gallery-archived"]').text()).toBe('1')
    expect(wrapper.find('[data-testid="chip-gallery-plugin"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="chip-gallery-shared"]').attributes('title')).toContain(
      'only the owner can change them'
    )
  })

  it('says when a search finds nothing instead of offering to create', async () => {
    const { wrapper, store } = mountGallery()
    store.gallery = [card]
    await wrapper.vm.$nextTick()

    await wrapper.get('[data-testid="input-gallery-search"]').setValue('zzz')
    expect(wrapper.get('[data-testid="state-gallery-no-results"]').text()).toContain('zzz')
    expect(wrapper.find('[data-testid="state-gallery-empty"]').exists()).toBe(false)
  })
})
