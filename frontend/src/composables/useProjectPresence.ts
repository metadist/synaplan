import { computed, ref, watch, type ComputedRef, type Ref } from 'vue'
import { useRepeatedLook } from '@/composables/useRepeatedLook'
import { useProjectNewsStore } from '@/stores/projectNews'
import { useProjectsStore } from '@/stores/projects'
import { isSharedProject } from '@/utils/projectAccess'
import { unsentTextIn } from '@/utils/unsentText'

const LOOK_MS = 60_000

export interface ProjectPresence {
  /** How the project was called that the person can no longer open; null while they can. */
  lostName: ComputedRef<string | null>
  /** What stood typed on the page when that became known. */
  typed: Ref<string[]>
}

/**
 * Whether the person may still be on the page of a project others are in.
 * The page looks now and then and when it is on screen again, and everything
 * that fails on it asks the same question. When the answer is no, what was
 * typed is kept before the page lets go of it. Opening a project also takes
 * its "new" dot away.
 */
export function useProjectPresence(
  projectId: Ref<string>,
  root: Ref<HTMLElement | null>
): ProjectPresence {
  const store = useProjectsStore()
  const news = useProjectNewsStore()
  const typed = ref<string[]>([])
  const project = computed(() => store.projectById(projectId.value))
  const lostName = computed(() => store.lost[projectId.value] ?? null)

  const look = useRepeatedLook({
    wanted: () => project.value !== undefined && isSharedProject(project.value),
    look: async () => {
      await store.stillThere(projectId.value)
      return LOOK_MS
    },
    onReturn: () => undefined,
  })

  // Before the page is drawn anew: the fields are still there. On the way to a
  // project that was lost before, they are those of the project left behind.
  watch([lostName, projectId], ([name, id], [, idBefore]) => {
    typed.value = name === null || id !== idBefore ? [] : unsentTextIn(root.value)
  })

  watch(
    [projectId, () => project.value !== undefined && isSharedProject(project.value)],
    () => look.lookNow(),
    { flush: 'post' }
  )

  watch(
    () => project.value !== undefined && news.unopened.has(projectId.value),
    (isNew) => {
      if (isNew) void news.opened(projectId.value)
    },
    { immediate: true }
  )

  return { lostName, typed }
}
