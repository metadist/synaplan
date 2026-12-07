import { computed, ref, watch } from 'vue'
import { useAuthStore } from '@/stores/auth'
import type { SearchKind, SearchResult } from './types'

export interface StoredRecent {
  id: string
  kind: SearchKind
  title: string
  subtitle?: string
  route?: string
}

const MAX_RECENTS = 8
const STORAGE_PREFIX = 'synaplan.search.recents.'

/**
 * Bumped after every write, here or in another tab, so an open palette reads
 * the list again and never writes a forgotten entry back.
 */
const revision = ref(0)

if (typeof window !== 'undefined') {
  window.addEventListener('storage', (event) => {
    if (event.key === null || event.key.startsWith(STORAGE_PREFIX)) revision.value++
  })
}

function read(key: string): StoredRecent[] {
  try {
    const raw = localStorage.getItem(key)
    const parsed: unknown = raw ? JSON.parse(raw) : []
    if (!Array.isArray(parsed)) return []
    return parsed.filter(
      (entry): entry is StoredRecent =>
        typeof entry === 'object' &&
        entry !== null &&
        typeof (entry as StoredRecent).id === 'string' &&
        typeof (entry as StoredRecent).title === 'string'
    )
  } catch {
    return []
  }
}

function write(key: string, list: StoredRecent[]): void {
  try {
    localStorage.setItem(key, JSON.stringify(list))
    revision.value++
  } catch {
    // Storage blocked (private mode) — recents are optional.
  }
}

/**
 * Drops one recent of the signed-in person, e.g. `chat:12` after that chat
 * was deleted or the server answered that it is gone, so "Recently opened"
 * never leads to a dead target. Writes nothing while an admin impersonates.
 */
export function forgetSearchRecent(id: string): void {
  const authStore = useAuthStore()
  if (authStore.isImpersonating || !authStore.user) return
  const key = `${STORAGE_PREFIX}${authStore.user.id}`
  const list = read(key)
  if (list.some((recent) => recent.id === id)) {
    write(
      key,
      list.filter((recent) => recent.id !== id)
    )
  }
}

/** Removes one person's recents from this device (logout). */
export function clearSearchRecents(userId: number | string): void {
  try {
    localStorage.removeItem(`${STORAGE_PREFIX}${userId}`)
  } catch {
    // Storage blocked — nothing was stored.
  }
}

/**
 * Recently opened palette results, per user and per device. Only ids,
 * titles and routes are stored — never snippets or file content. An admin
 * impersonating someone writes nothing, so neither sees the other's trail.
 */
export function useSearchRecents() {
  const authStore = useAuthStore()
  const storageKey = computed(() => `${STORAGE_PREFIX}${authStore.user?.id ?? 'guest'}`)
  const recents = ref<StoredRecent[]>(authStore.isImpersonating ? [] : read(storageKey.value))

  watch([storageKey, () => authStore.isImpersonating, revision], ([key, impersonating]) => {
    recents.value = impersonating ? [] : read(key)
  })

  const remember = (result: SearchResult) => {
    if (result.kind === 'ask' || result.kind === 'best') return
    if (authStore.isImpersonating) return
    const entry: StoredRecent = {
      id: result.id,
      kind: result.kind,
      title: result.title,
      subtitle: result.subtitle,
      route: result.route,
    }
    recents.value = [entry, ...recents.value.filter((r) => r.id !== entry.id)].slice(0, MAX_RECENTS)
    write(storageKey.value, recents.value)
  }

  return { recents, remember }
}
