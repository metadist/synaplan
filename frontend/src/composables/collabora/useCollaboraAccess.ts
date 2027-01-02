import type { Ref } from 'vue'
import type { CollaboraAccess, PostToCollabora } from '@/composables/useCollaboraFrame'

/** Collabora warns the person 15 minutes before the end, so the next access has to be there earlier. */
const RENEW_BEFORE_MS = 20 * 60 * 1000
const RENEW_AT_LEAST_AFTER_MS = 60 * 1000

/** Hands the editor its next access before the one it has ends, for as long as this frame is open. */
export function useCollaboraAccess(
  frame: Ref<HTMLIFrameElement | null>,
  fetchNext: () => Promise<CollaboraAccess>,
  post: PostToCollabora
) {
  let timer: ReturnType<typeof setTimeout> | undefined
  let isRenewing = false

  /** Call it once the access of the page is known. */
  function keep(access: CollaboraAccess): void {
    clearTimeout(timer)
    if (!frame.value) return
    timer = setTimeout(
      () => void renew(),
      Math.max(access.expiresAt - Date.now() - RENEW_BEFORE_MS, RENEW_AT_LEAST_AFTER_MS)
    )
  }

  async function renew(): Promise<void> {
    const open = frame.value
    if (isRenewing || !open) return
    isRenewing = true
    try {
      const access = await fetchNext()
      // Closed meanwhile, or opened anew with an access of its own.
      if (frame.value !== open) return
      post('Reset_Access_Token', { token: access.token, ttl: String(access.expiresAt) })
      keep(access)
    } catch {
      // Collabora asks again every two minutes until the access ends, and once more after that.
    } finally {
      isRenewing = false
    }
  }

  function stop(): void {
    clearTimeout(timer)
  }

  return { keep, renew, stop }
}
