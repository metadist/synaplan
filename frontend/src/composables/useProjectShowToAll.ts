import { useI18n } from 'vue-i18n'
import { useDialog } from '@/composables/useDialog'
import { useNotification } from '@/composables/useNotification'
import { useProjectShareProblem } from '@/composables/useProjectShareProblem'
import { useProjectBoardSwitch } from '@/stores/projectBoard'
import { useProjectsStore } from '@/stores/projects'

type What = 'item' | 'file' | 'mail'

/** What the question says about it; without a board nothing was taken from a file. */
const QUESTION = {
  item: ['projects.privacy.item', 'projects.privacy.item'],
  file: ['projects.privacy.file', 'projects.privacy.fileOnly'],
  mail: ['projects.privacy.mail', 'projects.privacy.mailOnly'],
} as const

/**
 * "Show to everyone" for one item or file that only the person sees. There
 * is no way back, so it asks first.
 */
export function useProjectShowToAll() {
  const { t } = useI18n()
  const { confirm } = useDialog()
  const notify = useNotification()
  const sayProblem = useProjectShareProblem()
  const projects = useProjectsStore()
  const board = useProjectBoardSwitch()

  /** What `show` answered; null when the person did not want it or it did not work. */
  return async function showToAll<T>(
    projectId: string,
    what: What,
    name: string,
    show: () => Promise<T>
  ): Promise<T | null> {
    const project = projects.projectById(projectId)
    const [withBoard, withoutBoard] = QUESTION[what]
    const ok = await confirm({
      title: t('projects.privacy.title'),
      message: t(project && board.onIn(project) ? withBoard : withoutBoard, { name }),
      confirmText: t('projects.privacy.show'),
      cancelText: t('common.cancel'),
    })
    if (!ok) return null
    try {
      const shown = await show()
      notify.success(t('projects.privacy.shown'))
      return shown
    } catch (error) {
      await sayProblem(projectId, error, 'projects.privacy.failed')
      return null
    }
  }
}
