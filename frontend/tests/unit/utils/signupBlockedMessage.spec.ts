import { describe, expect, it } from 'vitest'
import { signupBlockedText } from '@/utils/signupBlockedMessage'

const t = (key: string) => `t:${key}`

describe('signupBlockedText', () => {
  it('translates a known code', () => {
    expect(signupBlockedText(t, 'SIGNUP_PAUSED', 'Sign-up is paused')).toBe(
      't:auth.signupBlocked.paused'
    )
    expect(signupBlockedText(t, 'signup_closed', 'closed')).toBe('t:auth.signupBlocked.closed')
    expect(signupBlockedText(t, 'account_suspended', 'suspended')).toBe(
      't:auth.signupBlocked.suspended'
    )
    expect(signupBlockedText(t, 'SIGNUP_EDGE_REQUIRED', 'public website')).toBe(
      't:auth.signupBlocked.edgeRequired'
    )
  })

  it('translates the wrong-password limit of the sign-in form', () => {
    expect(signupBlockedText(t, 'LOGIN_RATE_LIMITED', 'Too many sign-in attempts.')).toBe(
      't:auth.signupBlocked.loginRateLimited'
    )
  })

  it('translates a wrong address or password', () => {
    expect(signupBlockedText(t, 'INVALID_CREDENTIALS', 'Invalid credentials')).toBe(
      't:auth.signupBlocked.invalidCredentials'
    )
  })

  it('never shows the raw busy body or transport texts', () => {
    expect(signupBlockedText(t, undefined, 'server_busy')).toBe('t:auth.signupBlocked.busy')
    expect(signupBlockedText(t, undefined, 'Network error')).toBe('t:auth.signupBlocked.network')
    expect(signupBlockedText(t, null, 'Registration failed')).toBe('t:auth.signupBlocked.failed')
    expect(signupBlockedText(t, null, 'Login failed')).toBe('t:auth.signupBlocked.loginFailed')
  })

  it("keeps the server's own sentence for an unknown answer", () => {
    expect(signupBlockedText(t, 'SOMETHING_NEW', 'A readable sentence.')).toBe(
      'A readable sentence.'
    )
  })
})
