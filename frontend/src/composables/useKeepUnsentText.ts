import { onScopeDispose, watch } from 'vue'
import { hasComposerDraft, moveComposerDraft } from '@/composables/useComposerDrafts'
import { useChatsStore } from '@/stores/chats'

/**
 * The open chat is taken away: deleted elsewhere, or no longer shared. What
 * stands unsent in its composer goes to the chat that opens in its place. When
 * that one has unsent text of its own, or there is none, a new chat gets it.
 */
export function useKeepUnsentText(): void {
  const chats = useChatsStore()
  /** The chat that went away, until another one has its text. */
  let closed: number | null = null
  let left = false

  // At once, before the composer reads what the next chat holds.
  watch(
    () => chats.activeChatId,
    (next) => {
      if (closed === null || next === null || next === closed || hasComposerDraft(next)) return
      moveComposerDraft(closed, next)
      closed = null
    },
    { flush: 'sync' }
  )

  chats.$onAction(({ name, args, after }) => {
    if (name !== 'releaseUnavailableChat' || chats.activeChatId !== args[0]) return
    closed = args[0]
    after(async () => {
      if (closed === null || left) return
      if (!hasComposerDraft(closed)) {
        closed = null
        return
      }
      await chats.findOrCreateEmptyChat()
      // The empty chat it found holds unsent text as well: one more is made.
      if (closed !== null && !left) await chats.createChat()
    })
  })

  onScopeDispose(() => (left = true))
}
