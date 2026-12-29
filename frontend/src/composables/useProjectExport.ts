import { useI18n } from 'vue-i18n'
import { useNotification } from '@/composables/useNotification'
import { projectExportApi, type ProjectExportPlan } from '@/services/api/projectExportApi'
import type { ProjectItem } from '@/services/api/projectsApi'
import { isNativeApp } from '@/services/api/nativeRuntime'
import {
  downloadProjectExport,
  SERVER_BUSY,
  startProjectExportDownload,
} from '@/services/projectExportDownload'
import { useProjectExportStore } from '@/stores/projectExport'
import { browserTimezone } from '@/utils/zonedDay'

const NOTICE_MS = 8000
/** A plan that does not come is given up, so the button works again. */
const PLAN_MS = 30000
const RUNNING = 'export_running'
const TOO_LARGE = 'export_too_large'
/** The server sends as many exports of other people as it may. */
const BUSY = 'export_busy'
/** What a refusal says in the person's words; any other one reads as "failed". */
const WORDS: Record<string, string> = {
  [RUNNING]: 'projects.export.running',
  [BUSY]: 'projects.export.busy',
  [SERVER_BUSY]: 'projects.export.serverBusy',
}

async function planOf(project: ProjectItem): Promise<ProjectExportPlan> {
  const waiting = new AbortController()
  const timer = setTimeout(() => waiting.abort(), PLAN_MS)
  try {
    return await projectExportApi.plan(project.id, waiting.signal)
  } finally {
    clearTimeout(timer)
  }
}

/**
 * Why the server sent no ZIP. Where its answer cannot be read, or the
 * groups are needed, the plan is asked again and tells.
 */
async function refusalOf(
  project: ProjectItem,
  group: string | null,
  code: string | null
): Promise<{ reason: string | null; plan: ProjectExportPlan | null }> {
  if (code !== null && (code !== TOO_LARGE || group !== null)) return { reason: code, plan: null }
  const plan = await planOf(project).catch(() => null)
  if (code !== null) return { reason: code, plan }
  if (plan?.running) return { reason: RUNNING, plan }
  if (plan?.busy) return { reason: BUSY, plan }
  return { reason: plan?.tooLarge && group === null ? TOO_LARGE : null, plan }
}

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
      const plan = await planOf(project)
      if (plan.running || plan.busy) {
        toasts.info(t(WORDS[plan.running ? RUNNING : BUSY]), NOTICE_MS)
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
      const started = toasts.push({
        type: 'info',
        message: t('projects.export.started'),
        duration: NOTICE_MS,
      })
      startProjectExportDownload(url, (code) => {
        toasts.remove(started)
        void refused(project, group, code)
      })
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
    } catch (error) {
      // The app cannot read why no ZIP came; the plan knows whether the server is full.
      const plan = await planOf(project).catch(() => null)
      if (!plan?.busy) throw error
      toasts.info(t(WORDS[BUSY]), NOTICE_MS)
    } finally {
      toasts.remove(line)
    }
  }

  /**
   * The browser asked for the ZIP and the server said no: between the plan
   * and the download another export began, the project grew over the limit,
   * or the server could not do it.
   */
  async function refused(
    project: ProjectItem,
    group: string | null,
    code: string | null
  ): Promise<void> {
    const { reason, plan } = await refusalOf(project, group, code)
    if (reason !== null && Object.hasOwn(WORDS, reason)) {
      toasts.info(t(WORDS[reason]), NOTICE_MS)
    } else if (reason === TOO_LARGE && group === null && plan?.tooLarge) {
      store.choosing = { project, groups: plan.groups }
    } else {
      toasts.error(t('projects.export.failed'))
    }
  }

  return { exportProject }
}
