import { authedFetch } from './authedFetch'
import { httpClient } from './httpClient'

type WidgetHeaders = Record<string, string> | undefined
type WidgetFetch = (url: string, init: RequestInit) => Promise<Response>

const isTestMode = (headers: WidgetHeaders): boolean => headers?.['X-Widget-Test-Mode'] === 'true'

/** The dashboard's test and internal chat send the session, an embedded widget never does. */
export function widgetCredentials(headers: WidgetHeaders): RequestCredentials {
  return isTestMode(headers) || headers?.['X-Widget-Internal-Mode'] === 'true' ? 'include' : 'omit'
}

/**
 * The fetch for a widget request. A test belongs to a signed-in person: when
 * the sign-in ran out while they typed, the server refuses with a 401, and the
 * request is sent again with a renewed one.
 */
export function widgetFetch(headers: WidgetHeaders): WidgetFetch {
  return isTestMode(headers) ? authedFetch : (url, init) => fetch(url, init)
}

/**
 * End a widget test: its chat, messages and uploaded files are deleted. The
 * request outlives the page. A page that is going away does not renew the
 * sign-in first; the hourly clean-up covers that case.
 */
export async function endWidgetTest(
  widgetId: string,
  sessionId: string,
  pageIsLeaving = false
): Promise<void> {
  await httpClient(
    `/api/v1/widgets/${encodeURIComponent(widgetId)}/test-sessions/${encodeURIComponent(sessionId)}`,
    { method: 'DELETE', keepalive: true, skipAuth: pageIsLeaving }
  )
}
