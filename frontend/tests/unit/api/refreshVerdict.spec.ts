import { describe, expect, it } from 'vitest'
import { refusalCode, SESSION_ENDED_CODES } from '@/services/api/refreshVerdict'

const json = (status: number, body: unknown): Response =>
  new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })

describe('refusalCode — does this answer end the session?', () => {
  it.each([
    ['NO_REFRESH_TOKEN', 401],
    ['INVALID_REFRESH_TOKEN', 401],
    ['OIDC_SESSION_EXPIRED', 401],
    ['IMPERSONATION_EXPIRED', 401],
    ['USER_NOT_FOUND', 401],
    ['ACCOUNT_SUSPENDED', 403],
  ])('yes for %s: Synaplan said so', async (code, status) => {
    expect(await refusalCode(json(status, { error: 'refused', code }))).toBe(code)
  })

  it.each([
    ['a 2xx', json(200, { success: true, code: 'IGNORED' })],
    ['a 502 of a restarting backend', new Response('Bad Gateway', { status: 502 })],
    ['a 503 that carries a code', json(503, { code: 'OIDC_PROVIDER_UNAVAILABLE' })],
    ['a 429', json(429, { code: 'RATE_LIMITED' })],
    ['a 408', json(408, { code: 'TIMEOUT' })],
    ['a 403 page that is not JSON', new Response('<html>Forbidden</html>', { status: 403 })],
    ['a 401 with JSON of somebody else', json(401, { message: 'Unauthorized' })],
    ['a 401 with an empty code', json(401, { code: '' })],
    ['a 403 of a gateway with a code of its own', json(403, { code: 'FORBIDDEN' })],
    ['a 401 of another Synaplan route', json(401, { error: 'refused', code: 'AUTH_FAILED' })],
    ['a 403 for an account that has to pay first', json(403, { code: 'ACCOUNT_PENDING_PAYMENT' })],
    ['a known code in other casing', json(401, { code: 'invalid_refresh_token' })],
    ['a 401 whose code is not text', json(401, { code: 401 })],
    ['a 401 with a JSON list', json(401, ['INVALID_REFRESH_TOKEN'])],
    ['a 401 with JSON null', json(401, null)],
    ['a 401 without a body', new Response(null, { status: 401 })],
  ])('no for %s', async (_label, response) => {
    expect(await refusalCode(response)).toBeNull()
  })

  it('knows every code the first table asks about, and no other', () => {
    expect([...SESSION_ENDED_CODES].sort()).toEqual(
      [
        'ACCOUNT_SUSPENDED',
        'IMPERSONATION_EXPIRED',
        'INVALID_REFRESH_TOKEN',
        'NO_REFRESH_TOKEN',
        'OIDC_SESSION_EXPIRED',
        'USER_NOT_FOUND',
      ].sort()
    )
  })

  it('leaves the body readable for the caller', async () => {
    const response = json(401, { code: 'INVALID_REFRESH_TOKEN', message: 'expired' })

    await refusalCode(response)

    expect(await response.json()).toMatchObject({ message: 'expired' })
  })
})
