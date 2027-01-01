import { isSafeRedirectPath } from '@/utils/pendingAuthRedirect'

/**
 * The way back to a connect page for a first sign-in in another tab.
 *
 * A new person leaves the connect page to create an account and confirms
 * their address from a mail. That link opens a new tab, which the
 * session-scoped redirect (`pendingAuthRedirect`) does not reach, so the
 * sign-in there would end in the chat while Synaplan Desktop, or a terminal,
 * is still waiting. This note sits in localStorage, is read once by the sign-in page
 * when nothing else says where to go, and only ever leads to the connect
 * page — which asks before it does anything.
 */

const RESUME_KEY = 'synaplan.desktopConnectResume'
const TTL_MS = 30 * 60 * 1000
const CONNECT_PATHS = ['/connect/desktop?', '/connect/coding?']

function isConnectPath(path: string): boolean {
  return isSafeRedirectPath(path) && CONNECT_PATHS.some((start) => path.startsWith(start))
}

interface Resume {
  path: string
  expiresAt: number
}

function drop(): void {
  try {
    localStorage.removeItem(RESUME_KEY)
  } catch {
    // Storage may be unavailable; signing in works without the note.
  }
}

/** Keep the connect page's address for the next sign-in in this browser. */
export function rememberDesktopConnect(path: string): void {
  if (!isConnectPath(path)) return
  try {
    const note: Resume = { path, expiresAt: Date.now() + TTL_MS }
    localStorage.setItem(RESUME_KEY, JSON.stringify(note))
  } catch {
    // Storage may be unavailable; the app's "Open the page again" still works.
  }
}

/** The person is back on the connect page, or went somewhere else on purpose. */
export function forgetDesktopConnect(): void {
  drop()
}

/**
 * Read the note once. `null` when there is none, when it is older than half
 * an hour, or when it is anything but a path to the connect page.
 */
export function takeDesktopConnectResume(): string | null {
  let raw: string | null
  try {
    raw = localStorage.getItem(RESUME_KEY)
  } catch {
    return null
  }
  if (!raw) return null
  drop()

  try {
    const note = JSON.parse(raw) as Partial<Resume>
    if (typeof note.path !== 'string' || typeof note.expiresAt !== 'number') return null
    if (note.expiresAt < Date.now()) return null
    if (!isConnectPath(note.path)) return null
    return note.path
  } catch {
    return null
  }
}
