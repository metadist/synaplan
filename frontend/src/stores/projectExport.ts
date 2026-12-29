import { ref, shallowRef } from 'vue'
import { defineStore } from 'pinia'
import type { ProjectItem } from '@/services/api/projectsApi'
import type { ProjectExportGroup } from '@/services/api/projectExportApi'

export const useProjectExportStore = defineStore('projectExport', () => {
  /** Whether the signed-in person can export. The project list says so; off until then. */
  const on = ref(false)
  /** An export is being started or, in the app, downloaded. */
  const busy = ref(false)
  /** A project that is too large for one export: the person picks its groups one by one. */
  const choosing = shallowRef<{ project: ProjectItem; groups: ProjectExportGroup[] } | null>(null)

  return { on, busy, choosing }
})
