import type { Ref } from 'vue'
import {
  hasPersistedDraft,
  movePersistedDraft,
  useAttachmentPersist,
  useAutoPersist,
  usePastedBlocksPersist,
  type PersistedChatAttachment,
} from '@/composables/useInputPersistence'

const CHAT_DRAFTS = 'chat'

/** Whether the chat composer holds something unsent for this chat in this browser. */
export function hasComposerDraft(chatId: number): boolean {
  return hasPersistedDraft(CHAT_DRAFTS, chatId)
}

/** The chat it was written for cannot be opened any more: another one gets what is unsent. */
export function moveComposerDraft(fromChatId: number, toChatId: number): void {
  movePersistedDraft(CHAT_DRAFTS, fromChatId, toChatId)
}

interface ComposerDraft<T extends PersistedChatAttachment> {
  text: Ref<string>
  /** Already-uploaded attachments (#1345). */
  files: Ref<T[]>
  pastedBlocks: Ref<Array<{ id: string; content: string }>>
}

interface ComposerDraftScope {
  chatId: Ref<number | null>
  /** An incognito session: drafts must never survive in localStorage. */
  disabled: Ref<boolean>
  /** The app is replacing the chat on screen, see `useAutoPersist`. */
  held: Ref<boolean>
}

/** Keeps the chat composer's text, attachments and pasted blocks as a draft per chat. */
export function useComposerDrafts<T extends PersistedChatAttachment>(
  draft: ComposerDraft<T>,
  scope: ComposerDraftScope
): { clearDrafts: () => void } {
  const { chatId, disabled, held } = scope
  const { clearInput } = useAutoPersist(draft.text, CHAT_DRAFTS, chatId, disabled, held)
  const { clearAttachments } = useAttachmentPersist(
    draft.files,
    CHAT_DRAFTS,
    chatId,
    disabled,
    held
  )
  const { clearPastedBlocks } = usePastedBlocksPersist(
    draft.pastedBlocks,
    CHAT_DRAFTS,
    chatId,
    disabled,
    held
  )

  return {
    clearDrafts: () => {
      clearInput()
      clearAttachments()
      clearPastedBlocks()
    },
  }
}
