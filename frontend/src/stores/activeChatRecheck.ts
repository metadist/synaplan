import { watch } from 'vue'
import { isProjectSharingEnabled } from '@/composables/useIamFeature'
import { useIncomingStore } from '@/stores/incoming'
import { useProjectsStore } from '@/stores/projects'

/**
 * A chat that is not among the person's own stays on screen while the lists
 * that could confirm it are on their way. Once such a list has arrived, a
 * chat it does not confirm (revoked share, stale storage) falls back.
 * `ready` says that the own list has loaded too, including when that list is
 * empty: a stored id is kept while incoming is still in flight, and skipping
 * the empty list left it selected. Sharing then hides the composer for good.
 */
export function recheckWhenListsArrive(chat: {
  ready: () => boolean
  /** A chat is on screen that is not among the person's own. */
  notOwn: () => boolean
  recheck: () => void
}): void {
  watch(
    () => useIncomingStore().loaded,
    (loaded) => {
      if (loaded && chat.ready()) chat.recheck()
    }
  )
  // An own chat, or the empty page of a new one, has nothing to do with the
  // projects: their list may come late and must not move the person elsewhere.
  watch(
    () => useProjectsStore().loaded && isProjectSharingEnabled(),
    (loaded) => {
      if (loaded && chat.ready() && chat.notOwn()) chat.recheck()
    }
  )
}
