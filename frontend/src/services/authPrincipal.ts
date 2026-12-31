/**
 * Tells the other tabs of this browser who is signed in (#623). The HttpOnly
 * cookies are shared between tabs, what a page has in memory is not.
 */
const AUTH_PRINCIPAL_KEY = 'synaplan_auth_principal'
const AUTH_PRINCIPAL_CHANNEL = 'synaplan_auth_principal'

export interface AuthPrincipal {
  userId: number | null
  /** The person signed out on purpose; without it a session may just have ended. */
  signedOut?: boolean
}

let channel: BroadcastChannel | null = null

export function announcePrincipal(principal: AuthPrincipal): void {
  if (typeof window === 'undefined') return
  const payload = { ...principal, ts: Date.now() }
  try {
    localStorage.setItem(AUTH_PRINCIPAL_KEY, JSON.stringify(payload))
  } catch {
    /* ignore quota / private mode */
  }
  try {
    channel?.postMessage(payload)
  } catch {
    /* ignore */
  }
}

function toPrincipal(data: unknown): AuthPrincipal {
  const { userId, signedOut } = (data ?? {}) as Partial<AuthPrincipal>
  return { userId: userId ?? null, signedOut: signedOut === true }
}

export function onPrincipalAnnounced(listener: (principal: AuthPrincipal) => void): void {
  if (typeof window === 'undefined') return
  if (typeof BroadcastChannel !== 'undefined') {
    try {
      channel = new BroadcastChannel(AUTH_PRINCIPAL_CHANNEL)
      channel.onmessage = (event: MessageEvent<unknown>) => listener(toPrincipal(event.data))
    } catch {
      channel = null
    }
  }
  window.addEventListener('storage', (event: StorageEvent) => {
    if (event.key !== AUTH_PRINCIPAL_KEY || event.newValue == null) return
    try {
      listener(toPrincipal(JSON.parse(event.newValue)))
    } catch {
      /* ignore malformed */
    }
  })
}
