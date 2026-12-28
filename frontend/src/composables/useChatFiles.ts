import { useI18n } from 'vue-i18n'

import type { ExistingAttachment } from '@/components/chat/composerAttachment'
import { useConversationFilePreview } from '@/composables/useConversationFilePreview'
import { useConversationFiles } from '@/composables/useConversationFiles'
import { useFileDrop } from '@/composables/useFileDrop'
import { useNotification } from '@/composables/useNotification'
import { conversationFilesApi } from '@/services/api/conversationFilesApi'
import { useChatsStore } from '@/stores/chats'

/** What the chat's files need from the composer. */
export interface ChatFilesComposer {
  uploadFiles: (files: File[]) => Promise<unknown> | void
  attachExistingFile: (file: ExistingAttachment) => void
}

/**
 * The files of the open chat: dropping files on the chat, the list of its
 * files, the preview, attaching one again, and taking one out of the chat.
 */
export function useChatFiles(composer: () => ChatFilesComposer | null) {
  const { t } = useI18n()
  const { error: showError, success: showSuccess } = useNotification()
  const chatsStore = useChatsStore()

  // Only a chat with a composer takes dropped files: a read-only shared chat
  // or the provider setup shows no overlay, so a drop is never silently lost.
  const drop = useFileDrop(
    (files) => composer()?.uploadFiles(files),
    () => composer() !== null
  )
  const { files, dismiss } = useConversationFiles()
  const preview = useConversationFilePreview(() => composer())

  // Take a file out of this chat. The list and the count update immediately:
  // the file stays in the user's files, so there is nothing to confirm.
  const remove = async (file: { id: number | null; name: string }): Promise<void> => {
    const chatId = chatsStore.activeChatId
    if (file.id === null || chatId == null) {
      return
    }
    const undo = dismiss(file.id)
    try {
      await conversationFilesApi.detachConversationFile(chatId, file.id)
      showSuccess(t('chat.conversationFiles.deleted', { name: file.name }))
    } catch {
      undo()
      showError(t('chat.conversationFiles.deleteFailed', { name: file.name }))
    }
  }

  return { drop, files, remove, ...preview }
}
