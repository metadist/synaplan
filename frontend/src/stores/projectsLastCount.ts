import { defineStore } from 'pinia'
import { computed, watch } from 'vue'
import { useAuthStore } from '@/stores/auth'
import { useProjectsStore } from '@/stores/projects'

const LAST_COUNT_KEY = 'projects-last-count'

/**
 * How many projects an account had when this device last read its list. Only
 * a number is kept: no name of a project outlives a sign-out.
 */
export function lastProjectCount(userId: number | null): number | null {
  if (userId === null) return null
  try {
    const seen: unknown = JSON.parse(localStorage.getItem(LAST_COUNT_KEY) ?? 'null')
    if (typeof seen !== 'object' || seen === null) return null
    const { user, count } = seen as { user?: unknown; count?: unknown }
    return user === userId && typeof count === 'number' && count >= 0 ? count : null
  } catch {
    return null
  }
}

/** `null` forgets: the account has no projects here (module off, or off for it). */
export function keepProjectCount(userId: number | null, count: number | null): void {
  try {
    if (userId === null || count === null) localStorage.removeItem(LAST_COUNT_KEY)
    else localStorage.setItem(LAST_COUNT_KEY, JSON.stringify({ user: userId, count }))
  } catch {
    // Storage can be blocked; the section then shows once the list has answered.
  }
}

/**
 * The place of the project list before the list has answered. The sidebar
 * and the phone menu hold `expected` rows free while the list is on its way,
 * so the chats underneath do not jump when it arrives. `expected` is null
 * once the list has answered, and for an account this device has not seen
 * with projects: nothing is held for it.
 */
export const useProjectsLastCountStore = defineStore('projectsLastCount', () => {
  const auth = useAuthStore()
  const list = useProjectsStore()
  const account = (): number | null => auth.user?.id ?? null

  const expected = computed(() => (list.loaded ? null : lastProjectCount(account())))

  watch(
    [() => list.loaded, () => list.available, () => list.projects.length],
    ([answered, here, count]) => {
      if (answered) keepProjectCount(account(), here ? count : null)
    },
    { immediate: true }
  )

  return { expected }
})
