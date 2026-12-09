// Pending (empty) folders — created locally before any file is uploaded into them.
// Persisted in localStorage so they survive reloads. They are removed automatically
// once the backend reports a real folder with the same name.
const PENDING_FOLDERS_STORAGE_KEY = 'synaplan:files:pending-folders'

export const loadPendingFolders = (): string[] => {
  try {
    const raw = localStorage.getItem(PENDING_FOLDERS_STORAGE_KEY)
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

export const savePendingFolders = (folders: string[]): void => {
  try {
    localStorage.setItem(PENDING_FOLDERS_STORAGE_KEY, JSON.stringify(folders))
  } catch (err) {
    console.warn('Failed to persist pending folders', err)
  }
}
