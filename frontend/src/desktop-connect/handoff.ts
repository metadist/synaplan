/**
 * The hand-over from /connect/desktop to Synaplan Desktop on the same computer.
 *
 * The app waits on a loopback port and opens the page with that port and a
 * `state` it made up. Once the person agrees, the page sends the browser back
 * to that port with a one-time pairing code and the same `state`; the app
 * exchanges the code for its key itself, so the key never reaches the browser.
 *
 * The target is always the loopback address. A link that names another host,
 * or anything but a port number, is not a request from the app and is refused.
 */

export interface DesktopConnectRequest {
  port: number
  state: string
  /** The computer's name as the app reports it; shown, never trusted. */
  name: string
}

const PORT_PATTERN = /^[0-9]{4,5}$/
const MIN_PORT = 1024
const MAX_PORT = 65535
const STATE_PATTERN = /^[A-Za-z0-9_-]{32,128}$/
const MAX_NAME_LENGTH = 100

/**
 * Read the app's request from the page's query. `null` when the page was not
 * opened by the app: a missing, repeated or malformed `port` or `state`.
 */
export function parseDesktopConnectRequest(
  query: Record<string, unknown>
): DesktopConnectRequest | null {
  const { port, state, name } = query
  if (typeof port !== 'string' || !PORT_PATTERN.test(port)) return null
  const portNumber = Number(port)
  if (portNumber < MIN_PORT || portNumber > MAX_PORT) return null
  if (typeof state !== 'string' || !STATE_PATTERN.test(state)) return null

  return {
    port: portNumber,
    state,
    name: typeof name === 'string' ? name.trim().slice(0, MAX_NAME_LENGTH) : '',
  }
}

/** Where the browser goes to give the app its pairing code. */
export function desktopCallbackUrl(request: DesktopConnectRequest, code: string): string {
  const url = new URL(`http://127.0.0.1:${request.port}/callback`)
  url.searchParams.set('code', code)
  url.searchParams.set('state', request.state)
  return url.toString()
}
