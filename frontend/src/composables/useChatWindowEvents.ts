import { useRouter } from 'vue-router'
import { useChatsStore } from '@/stores/chats'
import { prefetchSseToken } from '@/services/api/chatApi'

export interface ChatWindowEventsOptions {
  /** A memory badge in a message asks to open that memory. */
  onOpenMemory: (event: Event) => void
  /** A `[Message:ID]` badge asks to open that message. */
  onMessageReference: (event: Event) => void
  /** The demo CTA asks to open the provider setup. */
  openProviderSetup: () => void
  retryConversationAccess: () => void
}

/**
 * The window events the chat page answers while it is open, and the SSE
 * token warm-up when the tab comes back. `stop` removes every one of them.
 */
export function useChatWindowEvents(options: ChatWindowEventsOptions) {
  const router = useRouter()
  const chats = useChatsStore()

  function openFeedback(event: Event): void {
    const feedbackId = (event as CustomEvent<{ feedbackId?: number }>).detail?.feedbackId
    if (feedbackId) {
      void router.push({ name: 'feedbacks', query: { highlight: String(feedbackId) } })
    }
  }

  function openFirstRunSetup(): void {
    options.openProviderSetup()
  }

  /** A tab that comes back warms the token and rechecks a shared chat's access. */
  function onVisibilityChange(): void {
    if (document.visibilityState !== 'visible') return
    prefetchSseToken()
    const chatId = chats.activeChatId
    const access = chats.conversationAccess
    if (chats.conversationAccessFailed) {
      options.retryConversationAccess()
    } else if (chatId && (access === 'read' || access === 'use')) {
      void chats.loadConversationAccess(chatId)
    }
  }

  function listen(withToken: boolean): void {
    window.addEventListener('open-memory-dialog', options.onOpenMemory)
    window.addEventListener('open-feedback-dialog', openFeedback)
    window.addEventListener('open-first-run-setup', openFirstRunSetup)
    window.addEventListener('open-message-reference', options.onMessageReference)
    if (!withToken) return
    window.addEventListener('focus', prefetchSseToken)
    document.addEventListener('visibilitychange', onVisibilityChange)
  }

  function stop(): void {
    window.removeEventListener('open-memory-dialog', options.onOpenMemory)
    window.removeEventListener('open-feedback-dialog', openFeedback)
    window.removeEventListener('open-first-run-setup', openFirstRunSetup)
    window.removeEventListener('open-message-reference', options.onMessageReference)
    window.removeEventListener('focus', prefetchSseToken)
    document.removeEventListener('visibilitychange', onVisibilityChange)
  }

  return { listen, stop }
}
