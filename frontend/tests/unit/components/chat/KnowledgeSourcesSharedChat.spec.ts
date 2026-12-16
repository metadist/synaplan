import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import KnowledgeSources from '@/components/chat/KnowledgeSources.vue'
import chat from '@/i18n/locales/en/chat.json'
import { httpClient } from '@/services/api/httpClient'
import { useChatsStore } from '@/stores/chats'
import type { RagSourceRef } from '@/stores/history'
import { useIncognitoStore } from '@/stores/incognito'

vi.mock('@/services/api/httpClient', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@/services/api/httpClient')>()
  return { ...actual, httpClient: vi.fn() }
})

const source: RagSourceRef = {
  n: 1,
  chunkId: 'doc_2_24_0',
  fileId: 24,
  fileName: 'contract.pdf',
  groupKey: 'docs',
  startLine: 112,
  endLine: 119,
}

const mountSources = () =>
  mount(KnowledgeSources, {
    props: { sources: [source] },
    global: {
      plugins: [createI18n({ legacy: false, locale: 'en', messages: { en: chat } })],
      stubs: {
        MessageText: { props: ['content'], template: '<p>{{ content }}</p>' },
        RouterLink: { template: '<a><slot /></a>' },
      },
    },
  })

const openFirst = async (wrapper: ReturnType<typeof mountSources>) => {
  await wrapper.get('[data-testid="knowledge-source-open"]').trigger('click')
  await flushPromises()
}

describe('KnowledgeSources and who owns the chat', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.mocked(httpClient).mockReset()
    vi.mocked(httpClient).mockResolvedValue({
      success: true,
      ...source,
      text: 'Section 14.3 lets the customer end the contract',
    })
  })

  it.each(['read', 'use'] as const)(
    'opens the passage through a chat shared with me (%s) and offers no library link',
    async (access) => {
      const chats = useChatsStore()
      chats.activeChatId = 42
      chats.conversationAccess = access
      const wrapper = mountSources()

      expect(wrapper.text()).not.toContain('Open in Library')
      await openFirst(wrapper)

      expect(vi.mocked(httpClient).mock.calls[0][0]).toBe('/api/v1/chats/42/rag/chunks/doc_2_24_0')
      expect(wrapper.get('[data-testid="knowledge-source-passage"]').text()).toContain(
        'Section 14.3'
      )
    }
  )

  it('opens my own passage from my library', async () => {
    const chats = useChatsStore()
    chats.activeChatId = 42
    chats.conversationAccess = 'owner'
    const wrapper = mountSources()

    expect(wrapper.text()).toContain('Open in Library')
    await openFirst(wrapper)

    expect(vi.mocked(httpClient).mock.calls[0][0]).toBe('/api/v1/rag/chunks/doc_2_24_0')
  })

  it('reads a passage of my copy of a shared chat through the copy', async () => {
    const chats = useChatsStore()
    chats.activeChatId = 43
    chats.conversationAccess = 'owner'
    vi.mocked(httpClient).mockRejectedValueOnce(new Error('Passage not found'))
    const wrapper = mountSources()

    await openFirst(wrapper)

    expect(vi.mocked(httpClient).mock.calls.map((call) => call[0])).toEqual([
      '/api/v1/rag/chunks/doc_2_24_0',
      '/api/v1/chats/43/rag/chunks/doc_2_24_0',
    ])
    expect(wrapper.get('[data-testid="knowledge-source-passage"]').text()).toContain('Section 14.3')
  })

  it('opens my own passage in an incognito session on top of a shared chat', async () => {
    const chats = useChatsStore()
    chats.activeChatId = 42
    chats.conversationAccess = 'read'
    useIncognitoStore().active = true
    const wrapper = mountSources()

    expect(wrapper.text()).toContain('Open in Library')
    await openFirst(wrapper)

    expect(vi.mocked(httpClient).mock.calls[0][0]).toBe('/api/v1/rag/chunks/doc_2_24_0')
  })

  it('drops a slow passage when another source was opened meanwhile', async () => {
    useChatsStore().conversationAccess = 'owner'
    const second: RagSourceRef = { ...source, n: 2, chunkId: 'doc_2_24_1' }
    let finishFirst: (text: string) => void = () => {}
    const loadPassage = vi.fn((chunkId: string) =>
      chunkId === source.chunkId
        ? new Promise<string>((resolve) => (finishFirst = resolve))
        : Promise.resolve('The second passage')
    )
    const wrapper = mount(KnowledgeSources, {
      props: { sources: [source, second], loadPassage },
      global: {
        plugins: [createI18n({ legacy: false, locale: 'en', messages: { en: chat } })],
        stubs: {
          MessageText: { props: ['content'], template: '<p>{{ content }}</p>' },
          RouterLink: true,
        },
      },
    })
    const open = wrapper.findAll('[data-testid="knowledge-source-open"]')

    await open[0].trigger('click')
    await open[1].trigger('click')
    await flushPromises()
    finishFirst('The first passage')
    await flushPromises()

    expect(wrapper.get('[data-testid="knowledge-source-passage"]').text()).toBe(
      'The second passage'
    )
  })
})
