import { ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore } from '@/stores/history'
import { isAgentsEnabled } from '@/composables/useAgentsFeature'
import { openNewChat } from '@/composables/useNewChatOpening'
import {
  capturePinnedAgentForSend,
  goToFreshChat,
  shouldOpenFreshAssistantChat,
  usePinnedAssistant,
} from '@/composables/usePinnedAssistant'

/** Lets the chat view skip the history reload its chat-id watcher would start. */
export interface HistoryLoadSkip {
  skipNext: () => void
  release: () => void
}

/**
 * The assistant pinned through `?agentId=`: which thread its first message
 * goes to, whether Send may run yet, and which agent an outgoing message names.
 */
export function usePinnedAssistantThread(historyLoad: HistoryLoadSkip) {
  const route = useRoute()
  const router = useRouter()
  const authStore = useAuthStore()
  const chatsStore = useChatsStore()
  const historyStore = useHistoryStore()
  const pinned = usePinnedAssistant()
  const { queryAgentId } = pinned

  // Start chat (?agentId=) may still be leaving the previous thread. Send stays
  // off until that empty chat is the one on screen, so the first message cannot
  // land in the last conversation.
  const threadReady = ref(queryAgentId.value == null || !isAgentsEnabled())
  let bootstrapped = threadReady.value

  function stop(): Promise<void> {
    // A thread that already names the assistant keeps that pin on its messages.
    // Leave it for an empty chat first, then drop the address pin, so the next
    // message goes to the default model.
    return openNewChat(async () => {
      await chatsStore.findOrCreateEmptyChat()
      await goToFreshChat(router, route)
    })
  }

  async function openFreshThreadIfNeeded(): Promise<void> {
    if (!queryAgentId.value || !isAgentsEnabled() || !authStore.isAuthenticated) {
      threadReady.value = true
      return
    }
    if (!shouldOpenFreshAssistantChat(queryAgentId.value, historyStore.messages)) {
      threadReady.value = true
      return
    }
    threadReady.value = false
    const previousChatId = chatsStore.activeChatId
    historyLoad.skipNext()
    try {
      const chat = await chatsStore.findOrCreateEmptyChat()
      const chatId = chat?.id ?? chatsStore.activeChatId
      if (chatId && chatId !== previousChatId) {
        await historyStore.loadMessages(chatId)
      }
    } finally {
      if (chatsStore.activeChatId === previousChatId) {
        historyLoad.release()
      }
      threadReady.value = true
    }
  }

  /** The mount has settled the first chat: Send opens and the pin may follow the URL. */
  function markBootstrapped(): void {
    threadReady.value = true
    bootstrapped = true
  }

  function captureOutgoingAgentId(): number | null {
    return capturePinnedAgentForSend(isAgentsEnabled(), queryAgentId.value, historyStore.messages)
  }

  function outgoingAgentId(explicit?: number | null): number | undefined {
    if (explicit && explicit > 0) {
      return explicit
    }
    return captureOutgoingAgentId() ?? undefined
  }

  watch(queryAgentId, async (id) => {
    if (!bootstrapped) {
      return
    }
    if (!id || !authStore.isAuthenticated) {
      threadReady.value = true
      return
    }
    await openFreshThreadIfNeeded()
  })

  return {
    agentId: pinned.agentId,
    name: pinned.name,
    starterPrompts: pinned.starterPrompts,
    threadReady,
    isBootstrapped: () => bootstrapped,
    markBootstrapped,
    stop,
    openFreshThreadIfNeeded,
    captureOutgoingAgentId,
    outgoingAgentId,
  }
}
