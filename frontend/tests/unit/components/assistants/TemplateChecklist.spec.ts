import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import TemplateChecklist from '@/components/assistants/TemplateChecklist.vue'
import { useAgentBuilder } from '@/composables/useAgentBuilder'
import { useAgentsStore } from '@/stores/agents'
import { useChatsStore } from '@/stores/chats'
import { agentTemplatesApi } from '@/services/api/agentTemplatesApi'
import { agentsApi, emptyAgentDraft } from '@/services/api/agentsApi'
import enAssistants from '@/i18n/locales/en/assistants.json'

const pushMock = vi.fn()
const confirmMock = vi.fn()
vi.mock('@/composables/useDialog', () => ({ useDialog: () => ({ confirm: confirmMock }) }))
vi.mock('vue-router', () => ({
  useRouter: () => ({ push: pushMock }),
}))

const i18n = createI18n({
  legacy: false,
  locale: 'en',
  messages: { en: enAssistants },
})

describe('TemplateChecklist', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    pushMock.mockReset()
    confirmMock.mockReset()
    vi.restoreAllMocks()
  })

  it('does not claim checklistReady before template metadata loads', () => {
    vi.spyOn(agentTemplatesApi, 'list').mockReturnValue(new Promise(() => {}))
    const store = useAgentsStore()
    store.current = {
      id: 10,
      slug: 'offer-writer',
      name: 'Offer writer',
      description: null,
      icon: '',
      status: 'published',
      promptId: 1,
      parentId: null,
      source: 'template:offer-writer@2026.11.1',
      routable: false,
      publishedVersionId: 1,
      draft: emptyAgentDraft(),
      createdAt: 1,
      updatedAt: 1,
    }

    const wrapper = mount(TemplateChecklist, {
      global: { plugins: [i18n] },
    })

    expect(wrapper.find('[data-testid="text-template-ready"]').exists()).toBe(false)
  })

  it('clears knowledgeFolder requirement when ownFolder has uploaded files', async () => {
    vi.spyOn(agentTemplatesApi, 'list').mockResolvedValue({
      peopleCount: null,
      publishReviewRequired: false,
      templates: [
        {
          id: 'offer-writer',
          version: '2026.11.1',
          titleKey: 'templates.offerWriter.title',
          summaryKey: 'templates.offerWriter.summary',
          category: 'sales',
          tryIt: ['templates.offerWriter.try1'],
          requires: [
            {
              kind: 'knowledgeFolder',
              value: null,
              hintKey: 'templates.offerWriter.needsPriceList',
              optional: false,
              state: 'needsYou',
              action: 'chooseFolder',
            },
          ],
          usedBy: 1,
          installedAgentId: 10,
          installedVersion: '2026.11.1',
          updateAvailable: false,
        },
      ],
    })

    const store = useAgentsStore()
    store.current = {
      id: 10,
      slug: 'offer-writer',
      name: 'Offer writer',
      description: null,
      icon: '',
      status: 'published',
      promptId: 1,
      parentId: null,
      source: 'template:offer-writer@2026.11.1',
      routable: false,
      publishedVersionId: 1,
      draft: emptyAgentDraft(),
      createdAt: 1,
      updatedAt: 1,
    }

    const wrapper = mount(TemplateChecklist, {
      global: { plugins: [i18n] },
    })
    await flushPromises()

    useAgentBuilder().moreOpen.value = false
    await wrapper.get('[data-testid="btn-template-choose-folder"]').trigger('click')
    expect(useAgentBuilder().moreOpen.value).toBe(true)

    store.ownFileCount = 1
    await flushPromises()

    expect(wrapper.find('[data-testid="btn-template-choose-folder"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="text-template-ready"]').exists()).toBe(true)
  })

  it('hides update actions when viewing someone else shared assistant', async () => {
    vi.spyOn(agentTemplatesApi, 'list').mockResolvedValue({
      peopleCount: null,
      publishReviewRequired: false,
      templates: [
        {
          id: 'offer-writer',
          version: '2026.11.2',
          titleKey: 'templates.offerWriter.title',
          summaryKey: 'templates.offerWriter.summary',
          category: 'sales',
          tryIt: ['templates.offerWriter.try1'],
          requires: [],
          usedBy: 2,
          installedAgentId: 99,
          installedVersion: '2026.11.1',
          updateAvailable: true,
        },
      ],
    })

    const store = useAgentsStore()
    store.current = {
      id: 10,
      slug: 'offer-writer',
      name: 'Shared offer writer',
      description: null,
      icon: '',
      status: 'published',
      promptId: 1,
      parentId: null,
      source: 'template:offer-writer@2026.11.1',
      routable: false,
      publishedVersionId: 1,
      draft: emptyAgentDraft(),
      createdAt: 1,
      updatedAt: 1,
    }

    const wrapper = mount(TemplateChecklist, {
      global: { plugins: [i18n] },
    })
    await flushPromises()

    expect(wrapper.find('[data-testid="btn-template-update"]').exists()).toBe(false)
  })

  it('names the tasks an update of the template turns on again and waits for the yes', async () => {
    vi.spyOn(agentTemplatesApi, 'list').mockResolvedValue({
      peopleCount: null,
      publishReviewRequired: false,
      templates: [
        {
          id: 'offer-writer',
          version: '2026.12.1',
          titleKey: 'templates.offerWriter.title',
          summaryKey: 'templates.offerWriter.summary',
          category: 'sales',
          tryIt: [],
          requires: [],
          usedBy: 1,
          installedAgentId: 10,
          installedVersion: '2026.11.1',
          updateAvailable: true,
        },
      ],
    })
    // Before the update nothing has changed; the update is the change.
    vi.spyOn(agentsApi, 'triggers').mockResolvedValue({
      savedTasksEnabled: true,
      availableKinds: [],
      rows: [],
      unpublishedChanges: false,
      startsOnPublish: ['Weekly report'],
    })
    const update = vi.spyOn(agentTemplatesApi, 'update').mockRejectedValue(new Error('stop here'))
    const store = useAgentsStore()
    store.current = {
      id: 10,
      slug: 'offer-writer',
      name: 'Offer writer',
      description: null,
      icon: '',
      status: 'published',
      promptId: 1,
      parentId: null,
      source: 'template:offer-writer@2026.11.1',
      routable: false,
      publishedVersionId: 1,
      draft: emptyAgentDraft(),
      createdAt: 1,
      updatedAt: 1,
    }
    const wrapper = mount(TemplateChecklist, { global: { plugins: [i18n] } })
    await flushPromises()

    confirmMock.mockResolvedValue(false)
    await wrapper.get('[data-testid="btn-template-update"]').trigger('click')
    await flushPromises()
    expect(confirmMock.mock.calls[0]?.[0].message).toContain('· Weekly report')
    expect(update).not.toHaveBeenCalled()

    confirmMock.mockResolvedValue(true)
    await wrapper.get('[data-testid="btn-template-update"]').trigger('click')
    await flushPromises()
    expect(update).toHaveBeenCalledWith('offer-writer')
  })

  it.each([
    ['without a question when no task starts', [], false, true],
    ['after a yes when a task starts again', ['Weekly report'], true, true],
    ['not after a no', ['Weekly report'], false, false],
  ])('Try it publishes %s', async (_case, startsOnPublish, answer, published) => {
    vi.spyOn(agentTemplatesApi, 'list').mockResolvedValue({
      peopleCount: null,
      publishReviewRequired: false,
      templates: [],
    })
    const publishSpy = vi.spyOn(agentsApi, 'publish').mockResolvedValue({
      id: 2,
      version: 2,
      changelog: null,
      publishedByName: 'Demo',
      createdAt: 1,
    })

    vi.spyOn(agentsApi, 'triggers').mockResolvedValue({
      savedTasksEnabled: true,
      availableKinds: [],
      rows: [],
      startsOnPublish,
    })
    confirmMock.mockResolvedValue(answer)

    const store = useAgentsStore()
    const draft = emptyAgentDraft()
    draft.behaviour.starterPrompts = ['Write an offer for Müller GmbH for 10 licenses.']
    store.current = {
      id: 10,
      slug: 'offer-writer',
      name: 'Offer writer',
      description: null,
      icon: '',
      status: 'published',
      promptId: 1,
      parentId: null,
      source: 'template:offer-writer@2026.11.1',
      routable: false,
      publishedVersionId: 1,
      draft,
      createdAt: 1,
      updatedAt: 1,
    }

    const chatsStore = useChatsStore()
    vi.spyOn(chatsStore, 'loadChats').mockResolvedValue()
    const emptyChatSpy = vi
      .spyOn(chatsStore, 'findOrCreateEmptyChat')
      .mockResolvedValue({ id: 55, title: 'New Chat' } as never)

    const wrapper = mount(TemplateChecklist, {
      global: { plugins: [i18n] },
    })
    await flushPromises()

    await wrapper.get('[data-testid="btn-template-try-0"]').trigger('click')
    await flushPromises()

    expect(confirmMock).toHaveBeenCalledTimes(startsOnPublish.length)
    if (!published) {
      expect(publishSpy).not.toHaveBeenCalled()
      expect(pushMock).not.toHaveBeenCalled()
      return
    }
    expect(publishSpy).toHaveBeenCalledWith(10, '')
    expect(emptyChatSpy).toHaveBeenCalled()
    expect(pushMock).toHaveBeenCalledWith({
      name: 'chat',
      query: {
        agentId: '10',
        prefill: 'Write an offer for Müller GmbH for 10 licenses.',
      },
    })
  })
})
