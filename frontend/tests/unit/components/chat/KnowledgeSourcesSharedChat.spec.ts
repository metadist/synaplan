import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import KnowledgeSources from '@/components/chat/KnowledgeSources.vue'
import chat from '@/i18n/locales/en/chat.json'
import { httpClient } from '@/services/api/httpClient'
import type { RagSourceRef } from '@/stores/history'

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

const mountSources = (sharedChatId: number | null) =>
  mount(KnowledgeSources, {
    props: { sources: [source], sharedChatId },
    global: {
      plugins: [createI18n({ legacy: false, locale: 'en', messages: { en: chat } })],
      stubs: { MessageText: { props: ['content'], template: '<p>{{ content }}</p>' } },
    },
  })

describe('KnowledgeSources in a chat shared with me', () => {
  beforeEach(() => {
    vi.mocked(httpClient).mockReset()
    vi.mocked(httpClient).mockResolvedValue({
      success: true,
      ...source,
      text: 'Section 14.3 lets the customer end the contract',
    })
  })

  it('opens the passage through the shared chat and offers no library link', async () => {
    const wrapper = mountSources(42)

    expect(wrapper.text()).not.toContain('Open in Library')
    await wrapper.get('[data-testid="knowledge-source-open"]').trigger('click')
    await flushPromises()

    expect(vi.mocked(httpClient).mock.calls[0][0]).toBe('/api/v1/chats/42/rag/chunks/doc_2_24_0')
    expect(wrapper.get('[data-testid="knowledge-source-passage"]').text()).toContain(
      'Section 14.3'
    )
  })

  it('opens my own passage from my library', async () => {
    const wrapper = mount(KnowledgeSources, {
      props: { sources: [source] },
      global: {
        plugins: [createI18n({ legacy: false, locale: 'en', messages: { en: chat } })],
        stubs: { MessageText: true, RouterLink: { template: '<a><slot /></a>' } },
      },
    })

    expect(wrapper.text()).toContain('Open in Library')
    await wrapper.get('[data-testid="knowledge-source-open"]').trigger('click')
    await flushPromises()

    expect(vi.mocked(httpClient).mock.calls[0][0]).toBe('/api/v1/rag/chunks/doc_2_24_0')
  })
})
