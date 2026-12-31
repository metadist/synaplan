/**
 * `localStorage` for code that runs on pages we do not own. A browser can block
 * it (every access throws) or refuse a write when it is full. The widget then
 * works for this page view and forgets what it wanted to keep.
 */
export function readStored(key: string): string | null {
  try {
    return localStorage.getItem(key)
  } catch {
    return null
  }
}

export function writeStored(key: string, value: string): void {
  try {
    localStorage.setItem(key, value)
  } catch {
    // Not kept, see above.
  }
}

export function removeStored(key: string): void {
  try {
    localStorage.removeItem(key)
  } catch {
    // Nothing was kept, see above.
  }
}
