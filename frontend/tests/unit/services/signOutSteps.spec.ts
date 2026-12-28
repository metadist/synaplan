/**
 * A sign-out the server did not hear of leaves the session open there. The
 * page looks signed out either way, so the person is told.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const branding = vi.hoisted(() => ({ name: 'Acme Cloud' as string | undefined }))

vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({
    get branding() {
      if (undefined === branding.name) throw new Error('config store is gone')
      return { name: branding.name }
    },
  }),
}))

import { useNotification } from '@/composables/useNotification'
import { i18n } from '@/i18n'
import { warnOfUnconfirmedSignOut } from '@/services/signOutSteps'

const { notifications } = useNotification()

describe('warnOfUnconfirmedSignOut', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    notifications.value = []
    branding.name = 'Acme Cloud'
    i18n.global.locale.value = 'en'
  })

  afterEach(() => {
    vi.useRealTimers()
    i18n.global.locale.value = 'en'
  })

  it('warns that the session is still open on the server, and names it', async () => {
    await warnOfUnconfirmedSignOut()

    expect(notifications.value).toHaveLength(1)
    const [toast] = notifications.value
    expect(toast.type).toBe('warning')
    expect(toast.message).toContain('Signed out on this device only')
    expect(toast.message).toContain('Acme Cloud could not be reached')
    expect(toast.message).not.toContain('{name}')
  })

  it('stays long enough to be read while the page changes under it', async () => {
    await warnOfUnconfirmedSignOut()

    await vi.advanceTimersByTimeAsync(11_000)
    expect(notifications.value).toHaveLength(1)

    await vi.advanceTimersByTimeAsync(1000)
    expect(notifications.value).toHaveLength(0)
  })

  it('speaks the language of the page', async () => {
    i18n.global.locale.value = 'de'

    await warnOfUnconfirmedSignOut()

    expect(notifications.value[0].message).toContain('nur auf diesem Gerät abgemeldet')
  })

  it('never fails the sign-out when the warning cannot be shown', async () => {
    branding.name = undefined
    const logged = vi.spyOn(console, 'warn').mockImplementation(() => undefined)

    await expect(warnOfUnconfirmedSignOut()).resolves.toBeUndefined()

    expect(notifications.value).toHaveLength(0)
    expect(logged).toHaveBeenCalled()
    logged.mockRestore()
  })
})
