/**
 * What an answer to `POST /auth/refresh` that is not 2xx says about the session.
 *
 * The session is over only when Synaplan says so: a 4xx with a JSON body whose
 * `code` is one of the refusals of that endpoint ({@link SESSION_ENDED_CODES}).
 *
 * Everything else leaves the session alone: a network error, a 5xx, 408 or 429
 * (a restart, a deploy, a limit), and any 4xx that is not such a refusal — the
 * 403 page of a proxy, a captive portal, a bot filter, and JSON of a gateway
 * that happens to carry a `code` of its own. Ending the session on such an
 * answer made people type their password again, and in the app it deleted the
 * tokens from the Keychain for good.
 */

/**
 * Every code with which `POST /api/v1/auth/refresh` ends a session.
 *
 * `tests/refresh-refusal-codes.test.mjs` keeps this list and the endpoint in
 * step. A code this build does not know is "cannot tell": the person sees
 * the reconnect screen and can sign in again there; nothing is deleted.
 */
export const SESSION_ENDED_CODES: readonly string[] = [
  'NO_REFRESH_TOKEN',
  'INVALID_REFRESH_TOKEN',
  'OIDC_SESSION_EXPIRED',
  'IMPERSONATION_EXPIRED',
  'USER_NOT_FOUND',
  'ACCOUNT_SUSPENDED',
]

/** The server's refusal code, or null when the answer does not end the session. */
export async function refusalCode(response: Response): Promise<string | null> {
  const { status } = response
  if (status < 400 || status >= 500 || 408 === status || 429 === status) {
    return null
  }

  try {
    const body: unknown = await response.clone().json()
    if (null !== body && 'object' === typeof body && 'code' in body) {
      const { code } = body
      return 'string' === typeof code && SESSION_ENDED_CODES.includes(code) ? code : null
    }
  } catch {
    // Not JSON: something between the browser and Synaplan answered.
  }

  return null
}
