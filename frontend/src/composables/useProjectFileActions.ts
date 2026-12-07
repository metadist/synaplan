import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import type { ProjectFiles } from '@/composables/useProjectFiles'
import { useDialog } from '@/composables/useDialog'
import { useNotification } from '@/composables/useNotification'
import { useChatsStore } from '@/stores/chats'
import { useProjectChatsStore } from '@/stores/projectChats'
import { downloadFile } from '@/services/filesService'

type CreateKind = 'document' | 'sheet' | 'slides' | 'page'

/**
 * What a person does with one file of a project beyond moving it: download
 * it, delete it (a mail asks about its attachments), and start a chat that
 * makes a new file.
 */
export function useProjectFileActions(projectId: () => string, files: ProjectFiles) {
  const { t } = useI18n()
  const router = useRouter()
  const chats = useProjectChatsStore()
  const chatsStore = useChatsStore()
  const { confirm, choose } = useDialog()
  const { error: showError } = useNotification()

  async function download(fileId: number): Promise<void> {
    const file = files.files.value.find((f) => f.id === fileId)
    if (!file) return
    try {
      await downloadFile(file.id, file.name)
    } catch {
      showError(t('projects.files.downloadFailed'))
    }
  }

  /** Deleting a mail asks whether its attachments go too; keeping them is the default. */
  async function remove(fileId: number): Promise<void> {
    const file = files.files.value.find((f) => f.id === fileId)
    if (!file) return
    const attachments = files.files.value.filter((f) => f.parentId === fileId)
    const title = t('projects.files.removeTitle')
    if (attachments.length === 0) {
      const ok = await confirm({
        title,
        message: t('projects.files.removeMessage', { name: file.name }),
        confirmText: t('projects.files.remove'),
        cancelText: t('common.cancel'),
        danger: true,
      })
      if (ok) await files.remove([fileId])
      return
    }
    const picked = await choose({
      title,
      message: t('projects.files.removeMailMessage', attachments.length),
      confirmText: t('projects.files.removeMailOnly'),
      extraText: t('projects.files.removeMailAll'),
      cancelText: t('common.cancel'),
      danger: false,
    })
    if (picked === null) return
    const ids = picked === 'extra' ? [...attachments.map((f) => f.id), fileId] : [fileId]
    await files.remove(ids)
  }

  /** A new chat in the project with the sentence started; what it makes lands under Files. */
  async function createWithAi(kind: CreateKind): Promise<void> {
    try {
      const chat = await chats.create(projectId())
      // The chat is opened first: a chat that opens later empties the composer,
      // and the started sentence would be gone.
      chatsStore.setActiveChat(chat.id)
      await router.push({
        path: '/',
        query: { prefill: t(`projects.files.createPrompt.${kind}`) },
      })
    } catch {
      showError(t('projects.chats.createFailed'))
    }
  }

  return { download, remove, createWithAi }
}
