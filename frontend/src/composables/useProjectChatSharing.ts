import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useDialog } from '@/composables/useDialog'
import { useNotification } from '@/composables/useNotification'
import { useOpenProjectChat } from '@/composables/useOpenProjectChat'
import { useProjectShareProblem } from '@/composables/useProjectShareProblem'
import { projectsApi, type ProjectChatItem } from '@/services/api/projectsApi'
import { useProjectBoardStore, useProjectBoardSwitch } from '@/stores/projectBoard'
import { useProjectChatsStore } from '@/stores/projectChats'
import { useProjectsStore } from '@/stores/projects'
import { isSharedProject } from '@/utils/projectAccess'

/**
 * Sharing one of the person's own chats with everybody in the project, and
 * taking it back. Both ask first: sharing shows the chat from its beginning,
 * and taking it back leaves its files and what is on the board where they are.
 */
export function useProjectChatSharing(projectId: () => string) {
  const { t } = useI18n()
  const { confirm } = useDialog()
  const notify = useNotification()
  const projects = useProjectsStore()
  const chats = useProjectChatsStore()
  const board = useProjectBoardStore()
  const boardSwitch = useProjectBoardSwitch()
  const openChat = useOpenProjectChat()
  const sayProblem = useProjectShareProblem()
  /** The chat being shared or taken back. */
  const busy = ref<number | null>(null)

  /** Only the person whose chat it is decides, and only among other people. */
  function mayShare(chat: ProjectChatItem): boolean {
    const project = projects.projectById(projectId())
    return project !== undefined && isSharedProject(project) && !chat.owner
  }

  /** What the others see then, or no longer see. The board is named only where there is one. */
  function question(project: string, share: boolean): string {
    const shown = projects.projectById(project)
    if (shown && boardSwitch.onIn(shown)) {
      return t(share ? 'projects.chats.shareMessage' : 'projects.chats.takeBackMessage')
    }
    return t(share ? 'projects.chats.shareMessageFiles' : 'projects.chats.takeBackMessageFiles')
  }

  /**
   * What the server says about the chat after a request that failed: the
   * answer may have been lost on its way, or the chat deleted elsewhere.
   */
  async function whatBecameOf(project: string, chatId: number): Promise<'gone' | boolean | null> {
    try {
      await chats.refresh(project)
    } catch {
      return null
    }
    const now = chats.chatsOf(project).find((chat) => chat.id === chatId)
    return now ? now.shared === true : 'gone'
  }

  /** @returns whether it is as the person wanted */
  async function toggle(chat: ProjectChatItem): Promise<boolean> {
    if (busy.value !== null) return false
    const id = projectId()
    const share = chat.shared !== true
    const ok = await confirm({
      title: t(share ? 'projects.chats.shareTitle' : 'projects.chats.takeBackTitle'),
      message: question(id, share),
      confirmText: t(share ? 'projects.chats.share' : 'projects.chats.takeBack'),
      cancelText: t('common.cancel'),
    })
    if (!ok) return false
    busy.value = chat.id
    try {
      const changed = await projectsApi.setChatShared(id, chat.id, share)
      chats.set(
        id,
        chats.chatsOf(id).map((other) => (other.id === chat.id ? changed : other))
      )
    } catch (error) {
      const now = await whatBecameOf(id, chat.id)
      if (now === 'gone') {
        notify.info(t('chat.goneDeleted'))
        return false
      }
      if (now !== share) {
        await sayProblem(
          id,
          error,
          share ? 'projects.chats.shareFailed' : 'projects.chats.takeBackFailed'
        )
        return false
      }
    } finally {
      busy.value = null
    }
    notify.success(t(share ? 'projects.chats.shareDone' : 'projects.chats.takeBackDone'))
    openChat.follow(id)
    // What the board took from the chat is there for everybody now.
    if (share) board.revision++
    return true
  }

  return { busy, mayShare, toggle }
}
