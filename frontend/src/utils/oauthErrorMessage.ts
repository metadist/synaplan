import { signupBlockedI18nKey } from './signupBlockedMessage'

/** Codes only a provider sign-in ends with (`error_code` of its callback). */
const KEYS: Record<string, string> = {
  oidc_access_denied: 'auth.oidcAccessDenied',
  oidc_auth_failed: 'auth.oidcAuthFailed',
  oidc_not_authorized: 'auth.oidcNotAuthorized',
  oidc_partner_unavailable: 'auth.oidcPartnerUnavailable',
  login_restart: 'auth.loginRestart',
}

export interface OAuthFailure {
  errorCode?: string | null
  /** The permission the identity provider refused (`oidc_invalid_scope`). */
  scope?: string | null
  /** English text of the server or the app. Never shown as it is. */
  error?: string | null
}

/** The translated sentence for a failed provider sign-in, null when nothing is known about it. */
export function oauthErrorText(
  t: (key: string, named?: Record<string, unknown>) => string,
  { errorCode, scope, error }: OAuthFailure
): string | null {
  if ('oidc_invalid_scope' === errorCode) {
    return scope ? t('auth.oidcInvalidScope', { scope }) : t('auth.oidcInvalidScopeUnknown')
  }
  const key = (errorCode ? KEYS[errorCode] : null) ?? signupBlockedI18nKey(errorCode, error)
  return key ? t(key) : null
}
