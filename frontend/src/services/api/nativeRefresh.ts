/**
 * The app's half of `POST /auth/refresh`. It has no refresh cookie, so it
 * sends both of its tokens: the refresh token is the session, and the access
 * token to replace says who is viewed while an administrator uses "View as
 * user". The answer counts only while the app still holds what it sent.
 */
import {
  getNativeAccessToken,
  getNativeRefreshToken,
  setNativeTokens,
} from '@/services/api/nativeAuth'

export interface TokensToRenew {
  refreshToken: string | null
  accessToken: string | null
}

export function tokensToRenew(): TokensToRenew {
  return { refreshToken: getNativeRefreshToken(), accessToken: getNativeAccessToken() }
}

export function refreshRequest(sent: TokensToRenew): RequestInit {
  return { headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(sent) }
}

/**
 * False once somebody signed out, signed in anew, or changed to or from
 * viewing another account while the refresh was on its way. That last change
 * keeps the refresh token and replaces the access token alone, so both count:
 * a late answer would otherwise bring back the account just left.
 */
export function stillHolds(sent: TokensToRenew): boolean {
  return (
    sent.refreshToken === getNativeRefreshToken() && sent.accessToken === getNativeAccessToken()
  )
}

/** Keep the renewed tokens of the answer. A body that is not JSON must not fail the refresh. */
export async function keepRenewedTokens(response: Response, sent: TokensToRenew): Promise<void> {
  try {
    const data = await response.json()
    // The same look again: the session can change while the body arrives.
    if (stillHolds(sent)) {
      await setNativeTokens(data?.tokens)
    }
  } catch {
    // The tokens the app holds stay as they are.
  }
}
