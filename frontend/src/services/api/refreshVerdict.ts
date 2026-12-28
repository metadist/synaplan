/**
 * What an answer to `POST /auth/refresh` that is not 2xx says about the session.
 *
 * The session is over only when Synaplan says so: a 4xx with a JSON body that
 * carries a `code` (`NO_REFRESH_TOKEN`, `INVALID_REFRESH_TOKEN`,
 * `OIDC_SESSION_EXPIRED`, an account that may not sign in, …). Every refusal
 * of that endpoint has one.
 *
 * Everything else leaves the session alone: a network error, a 5xx, 408 or 429
 * (a restart, a deploy, a limit), and any 4xx whose body is not Synaplan's — the
 * 403 page of a proxy, a captive portal, a bot filter. Ending the session on
 * such an answer made people type their password again, and in the app it
 * deleted the tokens from the Keychain for good.
 */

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
      return 'string' === typeof code && '' !== code ? code : null
    }
  } catch {
    // Not JSON: something between the browser and Synaplan answered.
  }

  return null
}
