import { useI18n } from 'vue-i18n'
import { useNotification } from '@/composables/useNotification'
import { projectExportApi } from '@/services/api/projectExportApi'
import type { ProjectItem } from '@/services/api/projectsApi'
import { isNativeApp } from '@/services/api/nativeRuntime'
import { downloadProjectExport } from '@/services/projectExportDownload'
import { useProjectExportStore } from '@/stores/projectExport'
import { browserTimezone } from '@/utils/zonedDay'

const NOTICE_MS = 8000

/** Takes a project along as one ZIP, or one group of its files at a time. */
export function useProjectExport() {
  const { t } = useI18n()
  const store = useProjectExportStore()
  const toasts = useNotification()

  /** @param group only the files of this group, '' for those without one */
  async function exportProject(project: ProjectItem, group: string | null = null): Promise<void> {
    if (store.busy) {
      toasts.info(t('projects.export.running'))
      return
    }
    store.busy = true
    try {
      const plan = await projectExportApi.plan(project.id)
      if (plan.running) {
        toasts.info(t('projects.export.running'))
        return
      }
      if (group === null && plan.tooLarge) {
        store.choosing = { project, groups: plan.groups }
        return
      }
      if (plan.chatsLeftOut) toasts.info(t('projects.export.withoutChats'), NOTICE_MS)
      await download(project, group)
    } catch {
      toasts.error(t('projects.export.failed'))
    } finally {
      store.busy = false
    }
  }

  async function download(project: ProjectItem, group: string | null): Promise<void> {
    const url = projectExportApi.url(project.id, group, browserTimezone())
    const name = group ? `${project.name} - ${group}` : project.name
    if (!isNativeApp()) {
      toasts.info(t('projects.export.started'), NOTICE_MS)
      await downloadProjectExport(url, name)
      return
    }
    // The app downloads by itself: the line stays until the file is there.
    const line = toasts.push({ type: 'info', message: t('projects.export.inApp'), duration: 0 })
    try {
      const outcome = await downloadProjectExport(
        url,
        name,
        (percent) => {
          const shown = toasts.notifications.value.find((one) => one.id === line)
          if (shown && percent !== null) {
            shown.message = `${t('projects.export.inApp')} ${t('projects.export.percent', { percent })}`
          }
        },
        () => toasts.remove(line)
      )
      if (outcome.place === 'documents') {
        toasts.success(t('projects.export.inDocuments', { name: outcome.name }), NOTICE_MS)
      }
    } finally {
      toasts.remove(line)
    }
  }

  return { exportProject }
}
