import { authedFetch } from './authedFetch'
import { httpClient } from './httpClient'

type WidgetHeaders = Record<string, string> | undefined
type WidgetFetch = (url: string, init: RequestInit) => Promise<Response>

const isDashboardMode = (headers: WidgetHeaders): boolean =>
  headers?.['X-Widget-Test-Mode'] === 'true' || headers?.['X-Widget-Internal-Mode'] === 'true'

/** The dashboard's test and internal chat send the session, an embedded widget never does. */
export function widgetCredentials(headers: WidgetHeaders): RequestCredentials {
  return isDashboardMode(headers) ? 'include' : 'omit'
}

/**
 * The fetch for a widget request. The test and the internal chat belong to a
 * signed-in person: the native app sends its access token, and a request the
 * server refuses with a 401 is sent again with a renewed sign-in.
 */
export function widgetFetch(headers: WidgetHeaders): WidgetFetch {
  return isDashboardMode(headers) ? authedFetch : (url, init) => fetch(url, init)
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
