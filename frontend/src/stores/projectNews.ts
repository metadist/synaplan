import { defineStore } from 'pinia'
import { ref } from 'vue'
import { isProjectSharingEnabled } from '@/composables/useIamFeature'
import { iamApi } from '@/services/api/iamApi'
import type { ProjectItem } from '@/services/api/projectsApi'
import { ownsProject } from '@/utils/projectAccess'

const KIND = 'project'
const LOOK_MS = 60_000

/**
 * Which projects of others the person has not opened yet: they carry a dot
 * in the list. The server remembers it, so it is the same on every device.
 * Nothing is asked while no project of somebody else is in the list.
 */
export const useProjectNewsStore = defineStore('projectNews', () => {
  const unopened = ref(new Set<string>())
  /** Counts the reads and resets: an answer for a list that was replaced is not used. */
  let asked = 0
  let lookedAt = 0

  async function readFor(projects: ProjectItem[]): Promise<void> {
    const mine = ++asked
    if (!isProjectSharingEnabled() || projects.every(ownsProject)) {
      unopened.value = new Set()
      return
    }
    try {
      const items = await iamApi.listSharedWithMe(KIND)
      if (mine !== asked) return
      unopened.value = new Set(items.filter((item) => item.isNew).map((item) => String(item.id)))
    } catch {
      // The dot is an extra: what was known stays.
    }
  }

  /** The person opened it: the dot goes now, and on the server for the next time. */
  async function opened(projectId: string): Promise<void> {
    if (!unopened.value.has(projectId)) return
    unopened.value = new Set([...unopened.value].filter((id) => id !== projectId))
    try {
      await iamApi.markSharedItemSeen(KIND, projectId)
    } catch {
      // It comes back with the next read of the list, and with it this call.
    }
  }

  /** Reads the list again when somebody shared a project since. Asks at most once a minute. */
  async function lookFor(load: () => Promise<void>): Promise<void> {
    if (!isProjectSharingEnabled() || Date.now() - lookedAt < LOOK_MS) return
    lookedAt = Date.now()
    const waiting = await iamApi.countUnseenShared(KIND).catch(() => 0)
    if (waiting > unopened.value.size) await load()
  }

  function reset(): void {
    asked++
    lookedAt = 0
    unopened.value = new Set()
  }

  return { unopened, readFor, opened, lookFor, reset }
})
