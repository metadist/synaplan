import { useI18n } from 'vue-i18n'
import { useNotification } from '@/composables/useNotification'
import { ApiError } from '@/services/api/httpClient'
import { useProjectsStore } from '@/stores/projects'

/**
 * Why something was not shared with the people of a project. When nobody
 * else is in it any more, the page learns that and stops offering it; when
 * the person was taken out, the page says so itself.
 */
export function useProjectShareProblem() {
  const { t } = useI18n()
  const notify = useNotification()
  const projects = useProjectsStore()

  return async (projectId: string, error: unknown, otherwise: string): Promise<void> => {
    const code = error instanceof ApiError ? error.code : undefined
    if (code === 'content_blocked') {
      notify.error(t('projects.chats.shareBlocked'))
      return
    }
    if (!(await projects.refresh(projectId))) return
    if (code === 'project_not_shared') notify.info(t('projects.privacy.nobodyElse'))
    else notify.error(t(otherwise))
  }
}
