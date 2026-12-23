import { defineStore } from 'pinia'
import { ref } from 'vue'

/**
 * Says when the server wrote the status of a project's board anew: the
 * user channel reports it here, and the Overview of that project reads it.
 */
export const useProjectStatusStore = defineStore('projectStatus', () => {
  /** Counts up per project with each status the server wrote. */
  const written = ref<Record<string, number>>({})

  function wrote(projectId: string): void {
    written.value = { ...written.value, [projectId]: (written.value[projectId] ?? 0) + 1 }
  }

  return { written, wrote }
})
