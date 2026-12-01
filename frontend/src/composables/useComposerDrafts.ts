import type { Ref } from 'vue'
import {
  useAttachmentPersist,
  useAutoPersist,
  usePastedBlocksPersist,
  type PersistedChatAttachment,
} from '@/composables/useInputPersistence'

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
  const { clearInput } = useAutoPersist(draft.text, 'chat', chatId, disabled, held)
  const { clearAttachments } = useAttachmentPersist(draft.files, 'chat', chatId, disabled, held)
  const { clearPastedBlocks } = usePastedBlocksPersist(
    draft.pastedBlocks,
    'chat',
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
