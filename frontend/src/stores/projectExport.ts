import { ref, shallowRef } from 'vue'
import { defineStore } from 'pinia'
import type { ProjectItem } from '@/services/api/projectsApi'
import type { ProjectExportGroup } from '@/services/api/projectExportApi'

export const useProjectExportStore = defineStore('projectExport', () => {
  /** Whether the signed-in person can export their own projects. The project list says so; off until then. */
  const on = ref(false)
  /** An export is being started or, in the app, downloaded. */
  const busy = ref(false)
  /** A project that is too large for one export: the person picks its groups one by one. */
  const choosing = shallowRef<{ project: ProjectItem; groups: ProjectExportGroup[] } | null>(null)

  /** Somebody else's project goes by its owner; an older server does not say. */
  function onIn(project: Pick<ProjectItem, 'export'>): boolean {
    return project.export ?? on.value
  }

  return { on, busy, choosing, onIn }
})
