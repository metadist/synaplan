import { useI18n } from 'vue-i18n'
import type { ProjectChatItem } from '@/services/api/projectsApi'
import { useProjectsStore } from '@/stores/projects'
import { isSharedProject } from '@/utils/projectAccess'

/**
 * Whose chat of a project it is, or who sees the person's own one. Empty
 * while nobody else is in the project: there is nothing to tell apart.
 */
export function useProjectChatAudience(projectId: () => string): (chat: ProjectChatItem) => string {
  const { t } = useI18n()
  const projects = useProjectsStore()

  return (chat) => {
    const project = projects.projectById(projectId())
    if (!project || !isSharedProject(project)) return ''
    const owner = chat.owner?.name.trim()
    if (owner) return t('projects.from', { name: owner })
    if (chat.owner) return t('projects.chats.shared')
    return t(chat.shared === true ? 'projects.chats.shared' : 'projects.chats.private')
  }
}
