import { watch, type Ref } from 'vue'
import { useAuthStore } from '@/stores/auth'

/**
 * The requests of the model lists in the aiConfig store.
 *
 * Booting the chat asks for the catalog twice in the same tick: ChatView
 * loads it directly, and the model-mix store's ensureLoaded() checks for a
 * populated catalog, still finds it empty and asks again. The backend
 * serialises the two identical requests, so the second one answered seconds
 * late and held back everything ChatView awaits behind it — the chat list,
 * the first chat and with it the composer. Racing callers share the one
 * request that is already in flight ({@link shared}).
 *
 * The lists belong to the account signed in. After {@link invalidate}, an
 * answer that was asked for before is not handed on, so a list of the
 * account before never lands late.
 */
export function createModelListRequests(loading: Ref<boolean>) {
  let epoch = 0
  let inFlight: Promise<void> | null = null

  const run = async <T>(
    fetch: () => Promise<T>,
    apply: (value: T) => void,
    failure: string
  ): Promise<void> => {
    loading.value = true
    const askedIn = epoch
    try {
      const value = await fetch()
      if (askedIn === epoch) apply(value)
    } catch (error) {
      console.error(failure, error)
    } finally {
      if (askedIn === epoch) loading.value = false
    }
  }

  /** {@link run} once for callers that race; a call after it settled asks again. */
  const shared = <T>(
    fetch: () => Promise<T>,
    apply: (value: T) => void,
    failure: string
  ): Promise<void> => {
    if (inFlight) return inFlight
    const askedIn = epoch
    inFlight = run(fetch, apply, failure).finally(() => {
      if (askedIn === epoch) inFlight = null
    })
    return inFlight
  }

  return {
    run,
    shared,
    /** Whether a shared request is on its way. */
    pending: (): boolean => inFlight !== null,
    /** Drop every answer asked for until now. */
    invalidate: (): void => {
      epoch++
      inFlight = null
      loading.value = false
    },
  }
}

/**
 * Calls back with the id of the account signed in whenever that account or its
 * level changes; null after sign-out. A purchase or a restore in the app keeps
 * the id and changes the level, and with it the models the account may use.
 * Reading the same account again with the same level calls nothing.
 */
export function onSignedInAccountChange(callback: (next: number | null) => void): void {
  const auth = useAuthStore()
  watch([() => auth.user?.id ?? null, () => auth.user?.level ?? null], ([id]) => callback(id))
}
