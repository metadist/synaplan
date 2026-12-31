import { computed, ref, watch, type ComputedRef, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { ProjectFiles } from '@/composables/useProjectFiles'
import { useNotification } from '@/composables/useNotification'
import { useProjectsStore } from '@/stores/projects'
import type { ProjectSourceItem } from '@/services/api/projectsApi'

export interface ProjectSourceFile {
  /** The file on screen, or null. */
  file: ComputedRef<ProjectSourceItem | null>
  attachments: ComputedRef<ProjectSourceItem[]>
  open: (fileId: number) => Promise<void>
  close: () => void
}

/** The file an item of the board was read from, shown over the tab the person is on. */
export function useProjectSourceFile(
  projectId: Ref<string>,
  files: ProjectFiles,
  /** The file is no longer in the project: the items may still name it. */
  onGone: () => void
): ProjectSourceFile {
  const { t } = useI18n()
  const notify = useNotification()
  const projects = useProjectsStore()
  const openId = ref<number | null>(null)

  const file = computed(() => files.files.value.find((f) => f.id === openId.value) ?? null)
  const attachments = computed(() =>
    openId.value === null ? [] : files.files.value.filter((f) => f.parentId === openId.value)
  )

  async function open(fileId: number): Promise<void> {
    const project = projectId.value
    // The list on hand may be older than the item, or name a file somebody has removed since.
    await files.load()
    if (project !== projectId.value) return
    if (files.files.value.some((f) => f.id === fileId)) openId.value = fileId
    else if (await projects.stillThere(project)) {
      notify.error(t('projects.items.fileGone'))
      onGone()
    }
  }

  function close(): void {
    openId.value = null
  }

  watch(projectId, close)

  return { file, attachments, open, close }
}
