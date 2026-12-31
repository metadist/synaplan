// Pending (empty) folders — created locally before any file is uploaded into them.
// Persisted in localStorage so they survive reloads. They are removed automatically
// once the backend reports a real folder with the same name.
// One list per account: a folder's name is something its person typed, and the
// next one who signs in to this browser must not find it in their Library.
const PENDING_FOLDERS_STORAGE_KEY = 'synaplan:files:pending-folders'

const slotOf = (owner: number | null): string =>
  owner === null ? PENDING_FOLDERS_STORAGE_KEY : `${PENDING_FOLDERS_STORAGE_KEY}:u${owner}`

const readFolders = (key: string): string[] => {
  try {
    const raw = localStorage.getItem(key)
    if (!raw) return []
    const parsed: unknown = JSON.parse(raw)
    if (!Array.isArray(parsed)) return []
    const seen = new Set<string>()
    const normalized: string[] = []
    for (const value of parsed) {
      if (typeof value !== 'string') continue
      const trimmed = value.trim()
      if (trimmed === '' || seen.has(trimmed)) continue
      seen.add(trimmed)
      normalized.push(trimmed)
    }
    return normalized
  } catch {
    return []
  }
}

/** The list of an earlier version names no account: it goes to the one that reads it first. */
export const loadPendingFolders = (owner: number | null): string[] => {
  const own = readFolders(slotOf(owner))
  if (owner === null) return own
  const unowned = readFolders(PENDING_FOLDERS_STORAGE_KEY)
  try {
    localStorage.removeItem(PENDING_FOLDERS_STORAGE_KEY)
  } catch {
    return own
  }
  if (unowned.length === 0) return own
  const all = [...new Set([...own, ...unowned])]
  savePendingFolders(owner, all)
  return all
}

export const savePendingFolders = (owner: number | null, folders: string[]): void => {
  try {
    if (folders.length === 0) localStorage.removeItem(slotOf(owner))
    else localStorage.setItem(slotOf(owner), JSON.stringify(folders))
  } catch (err) {
    console.warn('Failed to persist pending folders', err)
  }
}

/** Another server numbers its accounts anew: no list may meet a stranger of the same number. */
export const forgetPendingFolders = (): void => {
  try {
    const keys = Array.from({ length: localStorage.length }, (_, index) => localStorage.key(index))
    for (const key of keys) {
      if (key?.startsWith(PENDING_FOLDERS_STORAGE_KEY)) localStorage.removeItem(key)
    }
  } catch {
    // A storage that refuses holds no list.
  }
}
