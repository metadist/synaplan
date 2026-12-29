import { beforeEach, describe, expect, it, vi } from 'vitest'
import { shallowMount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { computed, defineComponent, nextTick, ref } from 'vue'

import ChatComposerDock from '@/components/chat/ChatComposerDock.vue'
import type { ChatGates } from '@/composables/useChatGates'
import { openNewChat } from '@/composables/useNewChatOpening'
import { useAuthStore } from '@/stores/auth'
import { useChatsStore } from '@/stores/chats'
import { useSharedChatStore } from '@/stores/sharedChat'

vi.mock('@/services/api/httpClient', () => ({
  httpClient: vi.fn(),
  getConfigSync: () => ({ features: {} }),
}))

const file = { id: 3, name: 'notes.txt' }

/** The composer with what the dock puts beside its buttons and into its plus menu. */
const ChatInputSlots = defineComponent({
  name: 'ChatInput',
  props: { isStreaming: Boolean, sendLocked: Boolean, chatHandover: Boolean },
  setup: () => ({ anchor: () => null, close: () => undefined }),
  template:
    '<div><slot name="beside-plus" /><slot name="beside-model" /><slot name="plus-extra" :anchor="anchor" :close="close" /></div>',
})

function mountDock(canCompose: boolean, answering = false) {
  const wrapper = shallowMount(ChatComposerDock, {
    global: { stubs: { ChatInput: ChatInputSlots } },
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
      streaming: answering,
      runWorking: answering,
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

  it('offers nothing that acts on the chat New Chat is replacing', async () => {
    useAuthStore().user = { id: 7 } as ReturnType<typeof useAuthStore>['user']
    const wrapper = mountDock(true, true)
    const input = wrapper.getComponent(ChatInputSlots)
    const files = () => wrapper.findComponent({ name: 'ConversationFilesBar' })
    const picker = wrapper.getComponent({ name: 'ChatProjectPicker' })
    const plusRow = wrapper.getComponent({ name: 'ChatProjectPlusRow' })
    const offered = () => ({
      stop: input.props('isStreaming'),
      send: !input.props('sendLocked'),
      files: files().exists(),
      project: picker.props('enabled') && !picker.props('locked'),
      projectInPlusMenu: plusRow.props('enabled'),
    })
    const all = { stop: true, send: true, files: true, project: true, projectInPlusMenu: true }
    const none = {
      stop: false,
      send: false,
      files: false,
      project: false,
      projectInPlusMenu: false,
    }
    expect(offered()).toEqual(all)

    let finish = () => {}
    const opening = openNewChat(() => new Promise<void>((done) => (finish = done)))
    await nextTick()
    expect(offered()).toEqual(none)
    // Still there, so the row beside the model does not jump.
    expect(picker.props('enabled')).toBe(true)

    finish()
    await opening
    await nextTick()
    expect(offered()).toEqual(all)
  })

  it('lets a person in a shared chat use again what lies in their own account', () => {
    useAuthStore().user = { id: 1 } as never
    useChatsStore().activeChatId = 5
    useSharedChatStore().opened(5, 'm1')
    const sent = mountDock(true)
      .getComponent({ name: 'ConversationFilesBar' })
      .props('sentByReader') as (file: { id: number; mine?: boolean }) => boolean
    // The message a file came with may be further up than what is loaded.
    expect(sent({ id: 3, mine: true })).toBe(true)
    expect(sent({ id: 3, mine: false })).toBe(false)
    expect(sent({ id: 3 })).toBe(false)
  })

  it('offers to use a file again from its preview only to the person who sent it', async () => {
    useAuthStore().user = { id: 1 } as never
    useChatsStore().activeChatId = 5
    useSharedChatStore().opened(5, 'm1')
    const wrapper = mountDock(true)
    const files = wrapper.props('files') as unknown as {
      files: { value: object[] }
      conversationPreview: { value: object | null }
    }
    const offered = () => wrapper.get('chat-file-preview-stub').attributes('can-reattach')

    files.files.value = [{ ...file, id: 3, mine: false }]
    files.conversationPreview.value = { id: 3, filename: 'plan.txt', fileType: 'txt' }
    await nextTick()
    expect(offered()).toBe('false')

    files.files.value = [{ ...file, id: 3, mine: true }]
    await nextTick()
    expect(offered()).toBe('true')
  })
})
