import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import type { ProjectFiles } from '@/composables/useProjectFiles'
import { useNotification } from '@/composables/useNotification'
import { useProjectFileRemoval } from '@/composables/useProjectFileRemoval'
import { useProjectShowToAll } from '@/composables/useProjectShowToAll'
import { projectsApi } from '@/services/api/projectsApi'
import { useChatsStore } from '@/stores/chats'
import { useProjectChatsStore } from '@/stores/projectChats'
import { useProjectBoardStore } from '@/stores/projectBoard'
import { downloadFile } from '@/services/filesService'

type CreateKind = 'document' | 'sheet' | 'slides'

/**
 * What a person does with the files of a project beyond moving them: download
 * one, delete one (a mail asks about its attachments) or a selection, show one
 * to the others in the project, and start a chat that makes a new file. A file
 * somebody else added is not deleted: it leaves the project.
 */
export function useProjectFileActions(projectId: () => string, files: ProjectFiles) {
  const { t } = useI18n()
  const router = useRouter()
  const chats = useProjectChatsStore()
  const chatsStore = useChatsStore()
  const { error: showError } = useNotification()
  const board = useProjectBoardStore()
  const askToShow = useProjectShowToAll()
  const { remove, removeMany } = useProjectFileRemoval(files)

  async function download(fileId: number): Promise<void> {
    const file = files.files.value.find((f) => f.id === fileId)
    if (!file) return
    try {
      await downloadFile(file.id, file.name)
    } catch {
      showError(t('projects.files.downloadFailed'))
    }
  }

  /** A mail brings its attachments along, and a file what the board read out of it. */
  async function showToAll(fileId: number): Promise<void> {
    const file = files.files.value.find((f) => f.id === fileId)
    if (!file) return
    const id = projectId()
    const what = file.attachments > 0 ? 'mail' : 'file'
    const shown = await askToShow(id, what, file.name, () => projectsApi.showSource(id, fileId))
    await files.load()
    if (shown) board.revision++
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

  return { download, remove, removeMany, showToAll, createWithAi }
}
