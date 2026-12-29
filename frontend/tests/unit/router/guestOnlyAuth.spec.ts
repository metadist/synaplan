import { describe, expect, it } from 'vitest'
import { isGuestOnlyAuthRoute, wantedAfterSignIn } from '@/router/guestOnlyAuth'

describe('isGuestOnlyAuthRoute', () => {
  it('treats login and register as signed-out-only', () => {
    expect(isGuestOnlyAuthRoute('login')).toBe(true)
    expect(isGuestOnlyAuthRoute('register')).toBe(true)
  })

  it('leaves the rest of the app alone, including chat', () => {
    expect(isGuestOnlyAuthRoute('chat')).toBe(false)
    expect(isGuestOnlyAuthRoute('forgot-password')).toBe(false)
    expect(isGuestOnlyAuthRoute(undefined)).toBe(false)
    expect(isGuestOnlyAuthRoute(Symbol('login'))).toBe(false)
  })
})

describe('wantedAfterSignIn', () => {
  it('is the page the sign-in form was opened for', () => {
    expect(wantedAfterSignIn({ redirect: '/files?folder=3' })).toBe('/files?folder=3')
  })

  it.each([
    ['no page was asked for', {}],
    ['the page is another site', { redirect: 'https://evil.example/files' }],
    ['the page is protocol-relative', { redirect: '//evil.example' }],
    ['the page hides a host behind a backslash', { redirect: '/\\evil.example' }],
    ['the parameter is given twice', { redirect: ['/files', '/admin'] }],
    ['the parameter is empty', { redirect: '' }],
  ])('is nothing when %s', (_label, query) => {
    expect(wantedAfterSignIn(query)).toBeNull()
  })
})
