import { beforeEach, describe, expect, it, vi } from 'vitest'
import { shallowMount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { computed, ref } from 'vue'

import ChatComposerDock from '@/components/chat/ChatComposerDock.vue'
import type { ChatGates } from '@/composables/useChatGates'

vi.mock('@/services/api/httpClient', () => ({
  httpClient: vi.fn(),
  getConfigSync: () => ({ features: {} }),
}))

const file = { id: 3, name: 'notes.txt' }

function mountDock(canCompose: boolean) {
  const wrapper = shallowMount(ChatComposerDock, {
    props: {
      files: {
        files: ref([file]),
        remove: vi.fn(),
        conversationPreview: ref(null),
        previewConversationFile: vi.fn(),
        downloadConversationPreview: vi.fn(),
        attachConversationFile: vi.fn(),
        attachOpenPreview: vi.fn(),
      } as never,
      shared: {
        locked: ref(!canCompose),
        access: ref(canCompose ? null : 'read'),
        ownerName: ref('Ada'),
        canCompose: ref(canCompose),
        retrying: ref(false),
        retry: vi.fn(),
        continuing: ref(false),
        continueAsCopy: vi.fn(),
      } as never,
      landing: {
        needsProviderSetup: computed(() => false),
        freeApiStore: { busy: false },
        freeApiStart: { startErrorKey: ref(null), readyForSend: vi.fn() },
        freeApiStartsOnSend: computed(() => false),
      } as never,
      quoting: { pendingQuote: ref(null), clearPendingQuote: vi.fn() } as never,
      pinned: {
        agentId: ref(null),
        name: ref(''),
        threadReady: computed(() => true),
        stop: vi.fn(),
      } as never,
      gates: {} as ChatGates,
      isGuest: false,
      streaming: false,
      runWorking: false,
      runStopping: false,
      jumpVisible: false,
    },
  })
  return wrapper
}

describe('ChatComposerDock', () => {
  beforeEach(() => setActivePinia(createPinia()))

  it('gives a read-only viewer the shared banner and the files, but no composer', () => {
    const wrapper = mountDock(false)
    expect(wrapper.findComponent({ name: 'SharedConversationBanner' }).exists()).toBe(true)
    expect(wrapper.find('[data-testid="section-conversation-files-readonly"]').exists()).toBe(true)
    expect(wrapper.findComponent({ name: 'ChatInput' }).exists()).toBe(false)
  })

  it('hands send, stop and jump to the chat', async () => {
    const wrapper = mountDock(true)
    const input = wrapper.findComponent({ name: 'ChatInput' })
    expect(wrapper.findComponent({ name: 'SharedConversationBanner' }).exists()).toBe(false)

    await input.vm.$emit('send', 'hello')
    expect(wrapper.emitted('send')).toEqual([['hello', undefined]])

    await input.vm.$emit('stop')
    expect(wrapper.emitted('stop')).toHaveLength(1)

    await wrapper.findComponent({ name: 'ScrollToBottomButton' }).vm.$emit('jump')
    expect(wrapper.emitted('jump')).toHaveLength(1)
  })
})
