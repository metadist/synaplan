import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { useDialog } from '@/composables/useDialog'
import { useNotification } from '@/composables/useNotification'
import { ApiError } from '@/services/api/httpClient'
import { projectsApi, type ProjectItem } from '@/services/api/projectsApi'
import { useChatsStore } from '@/stores/chats'
import { useProjectsStore } from '@/stores/projects'
import { groupNames } from '@/utils/projectAccess'

/** The server's word for "a group brings this person in". */
const BY_GROUP = 'member_by_group'

/** Leaving the project of somebody else, with the words before and after it. */
export function useProjectLeave() {
  const { t } = useI18n()
  const { alert, confirm } = useDialog()
  const { error: showError, success } = useNotification()
  const router = useRouter()
  const store = useProjectsStore()
  const allChats = useChatsStore()

  function sayByGroup(groups: string): Promise<void> {
    return alert({
      title: t('projects.people.leave'),
      message: t('projects.people.byGroup', { groups }),
    })
  }

  /** The groups that bring the person into the project: with one of them it cannot be left. */
  async function groupsBringing(projectId: string): Promise<string> {
    const members = await projectsApi.members(projectId)
    return groupNames(members.find((member) => member.isYou)?.groups ?? [])
  }

  async function sayFailed(project: ProjectItem, error: unknown): Promise<void> {
    // Added to a group since the question.
    if (error instanceof ApiError && error.code === BY_GROUP) {
      const groups = await groupsBringing(project.id).catch(() => '')
      if (groups !== '') return sayByGroup(groups)
    }
    if (await store.stillThere(project.id)) showError(t('projects.people.leaveFailed'))
  }

  /** Says what goes along and what stays, then leaves. */
  async function leaveProject(project: ProjectItem): Promise<void> {
    try {
      const groups = await groupsBringing(project.id)
      if (groups !== '') return await sayByGroup(groups)
      const sure = await confirm({
        title: t('projects.people.leaveTitle', { name: project.name }),
        message: t('projects.people.leaveMessage'),
        confirmText: t('projects.people.leave'),
        cancelText: t('common.cancel'),
        danger: true,
      })
      if (!sure) return
      await store.leave(project.id)
    } catch (error) {
      return sayFailed(project, error)
    }
    success(t('projects.people.left', { name: project.name }))
    // The private chats are ordinary ones now, and a chat of the others is let go
    // of before the chat page would ask for it.
    await allChats.loadChats()
    if (router.currentRoute.value.params.id === project.id) await router.push('/')
  }

  return { leaveProject }
}
