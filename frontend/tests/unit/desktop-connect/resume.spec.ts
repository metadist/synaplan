import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  forgetDesktopConnect,
  rememberDesktopConnect,
  takeDesktopConnectResume,
} from '@/desktop-connect/resume'

const KEY = 'synaplan.desktopConnectResume'
const PAGE = `/connect/desktop?port=50123&state=${'a'.repeat(64)}&name=box`

describe('desktop connect resume', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it.each([
    ['Synaplan Desktop', PAGE],
    ['a terminal', '/connect/coding?code=7K3MPQ9XWR2T'],
  ])('gives the connect page of %s back once', (_label, page) => {
    rememberDesktopConnect(page)

    expect(takeDesktopConnectResume()).toBe(page)
    expect(takeDesktopConnectResume()).toBeNull()
  })

  it('has nothing to give when nobody left the connect page', () => {
    expect(takeDesktopConnectResume()).toBeNull()
  })

  it('forgets the page once the person is back on it', () => {
    rememberDesktopConnect(PAGE)
    forgetDesktopConnect()

    expect(takeDesktopConnectResume()).toBeNull()
  })

  it('lets go after half an hour', () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-11-30T10:00:00Z'))
    rememberDesktopConnect(PAGE)

    vi.setSystemTime(new Date('2026-11-30T10:29:00Z'))
    expect(localStorage.getItem(KEY)).not.toBeNull()

    vi.setSystemTime(new Date('2026-11-30T10:31:00Z'))
    expect(takeDesktopConnectResume()).toBeNull()
    expect(localStorage.getItem(KEY)).toBeNull()
  })

  it.each([
    ['another page', '/admin/people'],
    ['a look-alike path', '/connect/desktopish?port=50123'],
    ['another site', 'https://evil.example/connect/desktop?port=50123'],
    ['a protocol-relative address', '//evil.example/connect/desktop?port=50123'],
  ])('does not keep %s', (_label, path) => {
    rememberDesktopConnect(path)

    expect(localStorage.getItem(KEY)).toBeNull()
  })

  it.each([
    ['another page', { path: '/admin/people', expiresAt: Date.now() + 60_000 }],
    ['another site', { path: 'https://evil.example/', expiresAt: Date.now() + 60_000 }],
    ['no expiry', { path: PAGE }],
    ['a wrong shape', ['x']],
  ])('does not follow a planted note with %s', (_label, note) => {
    localStorage.setItem(KEY, JSON.stringify(note))

    expect(takeDesktopConnectResume()).toBeNull()
    expect(localStorage.getItem(KEY)).toBeNull()
  })

  it('survives a note that is not JSON', () => {
    localStorage.setItem(KEY, '{not json')

    expect(takeDesktopConnectResume()).toBeNull()
    expect(localStorage.getItem(KEY)).toBeNull()
  })
})
