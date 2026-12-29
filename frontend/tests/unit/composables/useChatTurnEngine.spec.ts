import { describe, expect, it, vi } from 'vitest'
import { shallowMount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h } from 'vue'
import { useChatTurnEngine } from '@/composables/useChatTurnEngine'
import { useChatsStore } from '@/stores/chats'
import type { Message } from '@/stores/history'

const stream = vi.hoisted(() => vi.fn(async () => {}))
vi.mock('@/composables/useChatStreamTurn', () => ({
  useChatStreamTurn: () => ({ streamAIResponse: stream }),
}))
vi.mock('vue-router', () => ({
  useRouter: () => ({ push: vi.fn() }),
  useRoute: () => ({ query: {} }),
}))

describe('useChatTurnEngine', () => {
  it('asks an edited question with what the composer shows', async () => {
    setActivePinia(createPinia())
    useChatsStore().activeChatId = 4
    const standingChoice = { modelId: 7, includeReasoning: true, ragGroupKey: 'Contracts' }
    const nothing = () => {}
    let engine!: ReturnType<typeof useChatTurnEngine>
    const Host = defineComponent({
      setup() {
        engine = useChatTurnEngine({
          isGuest: () => false,
          runChatId: () => 4,
          canRewrite: () => true,
          blocked: () => false,
          chatInput: () => ({ standingChoice: () => standingChoice }),
          scrollToBottom: nothing,
          followNewTurn: nothing,
          followContinuedAnswer: nothing,
          gates: {},
          memories: {},
          approvals: {},
          pinned: {},
          loads: { skip: {}, loadedChat: {} },
          onSent: nothing,
        } as unknown as Parameters<typeof useChatTurnEngine>[0])
        return () => h('div')
      },
    })
    shallowMount(Host)

    await engine.rewrites.editQuestion(
      { id: 'q1', role: 'user', parts: [] } as unknown as Message,
      'Better'
    )

    expect(stream).toHaveBeenCalledWith('Better', { ...standingChoice, linkVersion: undefined })
  })
})
