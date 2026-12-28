import { beforeEach, describe, expect, it, vi } from 'vitest'

const device = vi.hoisted(() => ({
  native: false,
  refreshToken: null as string | null,
  unreadable: false,
  /** What the next read of secure storage finds. */
  afterRead: null as { refreshToken: string | null; unreadable: boolean } | null,
  reads: 0,
}))

vi.mock('@/services/api/nativeRuntime', () => ({ isNativeApp: () => device.native }))

vi.mock('@/services/api/nativeAuth', () => ({
  hasNativeTokens: () => null !== device.refreshToken,
  nativeSessionUnknown: () => device.native && device.unreadable && null === device.refreshToken,
  loadNativeTokens: vi.fn(async () => {
    device.reads++
    if (device.afterRead) {
      device.refreshToken = device.afterRead.refreshToken
      device.unreadable = device.afterRead.unreadable
    }
  }),
}))

import { clearSessionHint, setSessionHint } from '@/services/sessionHint'
import { hasStoredSession, mayHoldSession, readStoredSession } from '@/services/storedSession'

beforeEach(() => {
  device.native = false
  device.refreshToken = null
  device.unreadable = false
  device.afterRead = null
  device.reads = 0
  clearSessionHint()
})

describe('storedSession in the browser', () => {
  it('goes by the session hint', async () => {
    expect(hasStoredSession()).toBe(false)
    expect(mayHoldSession()).toBe(false)
    expect(await readStoredSession()).toBe('none')

    setSessionHint()

    expect(hasStoredSession()).toBe(true)
    expect(mayHoldSession()).toBe(true)
    expect(await readStoredSession()).toBe('held')
    expect(device.reads).toBe(0)
  })

  it('cannot rule a session out when the hint is missing', async () => {
    localStorage.removeItem('sh')
    vi.resetModules()
    const { hasStoredSession, mayHoldSession, readStoredSession } =
      await import('@/services/storedSession')

    expect(hasStoredSession()).toBe(false)
    expect(mayHoldSession()).toBe(true)
    expect(await readStoredSession()).toBe('unknown')
  })
})

describe('storedSession in the app', () => {
  beforeEach(() => {
    device.native = true
  })

  it('goes by the refresh token, not by the hint', async () => {
    setSessionHint()
    expect(hasStoredSession()).toBe(false)

    device.refreshToken = 'stored-refresh-token'
    expect(hasStoredSession()).toBe(true)
    expect(await readStoredSession()).toBe('held')
  })

  it('cannot rule a session out while secure storage is unreadable', async () => {
    device.unreadable = true
    device.afterRead = { refreshToken: null, unreadable: true }

    expect(hasStoredSession()).toBe(false)
    expect(mayHoldSession()).toBe(true)
    expect(await readStoredSession()).toBe('unknown')
    expect(device.reads).toBe(1)
  })

  it('reads again and finds the session once the phone is unlocked', async () => {
    device.unreadable = true
    device.afterRead = { refreshToken: 'stored-refresh-token', unreadable: false }

    expect(await readStoredSession()).toBe('held')
  })

  it('reads again and finds that nobody is signed in', async () => {
    device.unreadable = true
    device.afterRead = { refreshToken: null, unreadable: false }

    expect(await readStoredSession()).toBe('none')
    expect(mayHoldSession()).toBe(false)
  })
})
