import { describe, expect, it } from 'vitest'
import { oauthErrorText } from '@/utils/oauthErrorMessage'

const t = (key: string, named?: Record<string, unknown>) =>
  named ? `t:${key}:${JSON.stringify(named)}` : `t:${key}`

describe('oauthErrorText', () => {
  it('translates the codes only a provider sign-in ends with', () => {
    expect(oauthErrorText(t, { errorCode: 'oidc_access_denied' })).toBe('t:auth.oidcAccessDenied')
    expect(oauthErrorText(t, { errorCode: 'login_restart' })).toBe('t:auth.loginRestart')
  })

  it('names the refused permission when the server knows it', () => {
    expect(oauthErrorText(t, { errorCode: 'oidc_invalid_scope', scope: 'groups' })).toBe(
      't:auth.oidcInvalidScope:{"scope":"groups"}'
    )
    expect(oauthErrorText(t, { errorCode: 'oidc_invalid_scope' })).toBe(
      't:auth.oidcInvalidScopeUnknown'
    )
  })

  it('knows the refusals every sign-in shares', () => {
    expect(oauthErrorText(t, { errorCode: 'signup_closed' })).toBe('t:auth.signupBlocked.closed')
    expect(oauthErrorText(t, { error: 'Network error' })).toBe('t:auth.signupBlocked.network')
  })

  it('has no sentence for an unknown reason, and never hands back the English one', () => {
    expect(oauthErrorText(t, { error: 'Failed to authenticate with Google' })).toBeNull()
    expect(oauthErrorText(t, { errorCode: 'something_new', error: 'Some text' })).toBeNull()
    expect(oauthErrorText(t, {})).toBeNull()
  })
})
