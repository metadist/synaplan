/**
 * The app's session is the refresh token in the Keychain / Keystore.
 *
 * A read on a locked phone is "cannot tell", read again later. iOS answers it
 * with "no item" (the plugin resolves null), Android with an error; both are
 * modelled here. A write is awaited, and one that fails is written again.
 * Nothing here may turn a locked phone into a sign-out.
 */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const AFTER_FIRST_UNLOCK_THIS_DEVICE_ONLY = 3

const keychain = vi.hoisted(() => ({
  items: new Map<string, string>(),
  /** Every read fails with an error, the way Android reports storage it cannot decrypt. */
  locked: false,
  /** Every read answers "no item", the way iOS reports a Keychain it may not open. */
  refused: false,
  /** Milliseconds a delete takes. */
  slowRemoval: 0,
  /** Writes never answer, as a storage plugin that hangs. */
  stuck: false,
  /** Runs while a read is on its way. */
  duringRead: null as (() => void) | null,
  /** Every write and delete fails. */
  readOnly: false,
  access: null as number | null,
  writes: [] as string[],
  removals: [] as string[],
}))

function osError(): Error {
  return Object.assign(new Error('Interaction with the Keychain is not allowed'), {
    code: 'osError',
  })
}

vi.mock('@aparajita/capacitor-secure-storage', () => ({
  KeychainAccess: { whenUnlocked: 0, afterFirstUnlockThisDeviceOnly: 3 },
  SecureStorage: {
    setDefaultKeychainAccess: vi.fn(async (access: number) => {
      keychain.access = access
    }),
    getItem: vi.fn(async (key: string) => {
      if (keychain.locked) throw osError()
      // What the Keychain says is decided when the read is asked, not when it answers.
      const refused = keychain.refused
      await Promise.resolve()
      keychain.duringRead?.()
      if (refused) return null
      return keychain.items.get(key) ?? null
    }),
    setItem: vi.fn(async (key: string, value: string) => {
      if (keychain.stuck) await new Promise(() => undefined)
      if (keychain.readOnly) throw osError()
      keychain.writes.push(key)
      keychain.items.set(key, value)
    }),
    removeItem: vi.fn(async (key: string) => {
      if (keychain.readOnly) throw osError()
      if (keychain.slowRemoval > 0) {
        await new Promise((resolve) => setTimeout(resolve, keychain.slowRemoval))
      }
      keychain.removals.push(key)
      keychain.items.delete(key)
    }),
    clear: vi.fn(async () => {
      if (keychain.readOnly) throw osError()
      keychain.items.clear()
    }),
  },
}))

vi.mock('@/services/api/nativeRuntime', () => ({
  isNativeApp: () => true,
  getNativeApiBaseUrl: () => 'https://synaplan.example.test',
}))

/** A fresh start of the app: module state is empty, the Keychain is what it was. */
async function startApp() {
  vi.resetModules()
  return import('@/services/api/nativeAuth')
}

/** The app is in front (`visible`) or behind a lock screen or another app (`hidden`). */
function show(state: 'visible' | 'hidden'): void {
  Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => state })
}

function storedKey(prefix: 'syn_native_at_' | 'syn_native_rt_'): string {
  const key = [...keychain.items.keys()].find((name) => name.startsWith(prefix))
  if (undefined === key) throw new Error(`nothing stored under ${prefix}`)
  return key
}

describe('nativeAuth — the tokens in secure storage', () => {
  beforeEach(() => {
    keychain.items.clear()
    keychain.locked = false
    keychain.refused = false
    keychain.slowRemoval = 0
    keychain.stuck = false
    keychain.duringRead = null
    keychain.readOnly = false
    keychain.access = null
    keychain.writes = []
    keychain.removals = []
    localStorage.clear()
    show('visible')
  })

  afterEach(() => {
    vi.clearAllMocks()
  })

  it('resolves a sign-in only when both tokens are in secure storage', async () => {
    const auth = await startApp()

    await auth.setNativeTokens({ accessToken: 'access-1', refreshToken: 'refresh-1' })

    expect(keychain.items.get(storedKey('syn_native_at_'))).toBe('access-1')
    expect(keychain.items.get(storedKey('syn_native_rt_'))).toBe('refresh-1')
  })

  it('is signed in again after a restart', async () => {
    await (await startApp()).setNativeTokens({ accessToken: 'access-1', refreshToken: 'refresh-1' })

    const restarted = await startApp()
    expect(restarted.hasNativeTokens()).toBe(false)
    await restarted.loadNativeTokens()

    expect(restarted.hasNativeTokens()).toBe(true)
    expect(restarted.getNativeRefreshToken()).toBe('refresh-1')
    expect(restarted.getNativeAccessToken()).toBe('access-1')
    expect(restarted.nativeSessionUnknown()).toBe(false)
  })

  it('asks the Keychain for items that can be read while the phone is locked', async () => {
    const auth = await startApp()

    await auth.loadNativeTokens()

    expect(keychain.access).toBe(AFTER_FIRST_UNLOCK_THIS_DEVICE_ONLY)
  })

  it('cannot tell on a locked phone, and finds the session when it is read again', async () => {
    await (await startApp()).setNativeTokens({ accessToken: 'access-1', refreshToken: 'refresh-1' })

    const restarted = await startApp()
    keychain.locked = true
    await restarted.loadNativeTokens()

    expect(restarted.hasNativeTokens()).toBe(false)
    expect(restarted.nativeSessionUnknown()).toBe(true)
    // Nothing was deleted because of the failed read.
    expect(keychain.removals).toEqual([])

    keychain.locked = false
    await restarted.loadNativeTokens()

    expect(restarted.nativeSessionUnknown()).toBe(false)
    expect(restarted.getNativeRefreshToken()).toBe('refresh-1')
  })

  it('cannot tell behind a lock screen, where iOS answers "no item" for an item that is there', async () => {
    await (await startApp()).setNativeTokens({ accessToken: 'access-1', refreshToken: 'refresh-1' })

    const restarted = await startApp()
    keychain.refused = true
    show('hidden')
    await restarted.loadNativeTokens()

    expect(restarted.hasNativeTokens()).toBe(false)
    expect(restarted.nativeSessionUnknown()).toBe(true)

    // The person unlocks the phone and opens the app.
    keychain.refused = false
    show('visible')
    await restarted.loadNativeTokens()

    expect(restarted.nativeSessionUnknown()).toBe(false)
    expect(restarted.getNativeRefreshToken()).toBe('refresh-1')
    expect(restarted.getNativeAccessToken()).toBe('access-1')
  })

  it('cannot tell when the read was asked behind the lock screen and answered in front', async () => {
    await (await startApp()).setNativeTokens({ accessToken: 'access-1', refreshToken: 'refresh-1' })

    const restarted = await startApp()
    keychain.refused = true
    show('hidden')
    keychain.duringRead = () => {
      // The person opens the app while the read is still on its way.
      keychain.refused = false
      show('visible')
    }
    await restarted.loadNativeTokens()

    expect(restarted.nativeSessionUnknown()).toBe(true)

    keychain.duringRead = null
    await restarted.loadNativeTokens()
    expect(restarted.getNativeRefreshToken()).toBe('refresh-1')
  })

  it('does not hold a sign-in up when storage never answers, and writes again later', async () => {
    vi.useFakeTimers()
    try {
      const auth = await startApp()
      keychain.stuck = true

      let signedIn = false
      void auth.setNativeTokens({ accessToken: 'access-1', refreshToken: 'refresh-1' }).then(() => {
        signedIn = true
      })
      await vi.advanceTimersByTimeAsync(9999)
      expect(signedIn).toBe(false)
      // Two writes, five seconds each.
      await vi.advanceTimersByTimeAsync(1)
      expect(signedIn).toBe(true)
      expect(auth.getNativeRefreshToken()).toBe('refresh-1')

      keychain.stuck = false
      await auth.saveUnsavedNativeTokens()
      expect(keychain.items.get(storedKey('syn_native_rt_'))).toBe('refresh-1')
    } finally {
      vi.useRealTimers()
    }
  })

  it('is signed out when the app is in front and storage holds nothing', async () => {
    const auth = await startApp()

    await auth.loadNativeTokens()

    expect(auth.hasNativeTokens()).toBe(false)
    expect(auth.nativeSessionUnknown()).toBe(false)
  })

  it('finds a session at a later read that an earlier one answered with "no item"', async () => {
    await (await startApp()).setNativeTokens({ accessToken: 'access-1', refreshToken: 'refresh-1' })

    const restarted = await startApp()
    keychain.refused = true
    await restarted.loadNativeTokens()
    expect(restarted.hasNativeTokens()).toBe(false)

    keychain.refused = false
    await restarted.loadNativeTokens()

    expect(restarted.getNativeRefreshToken()).toBe('refresh-1')
  })

  it('deletes nothing on a silent sign-out of an app that never read its tokens', async () => {
    await (await startApp()).setNativeTokens({ accessToken: 'access-1', refreshToken: 'refresh-1' })

    const restarted = await startApp()
    keychain.refused = true
    show('hidden')
    await restarted.loadNativeTokens()
    await restarted.clearNativeTokens()

    expect(keychain.removals).toEqual([])
    expect(keychain.items.size).toBe(2)
    // Still "cannot tell": the next read may find the session.
    expect(restarted.nativeSessionUnknown()).toBe(true)
  })

  it('does not bring a token back whose delete has not reached storage', async () => {
    const auth = await startApp()
    await auth.setNativeTokens({ accessToken: 'access-1', refreshToken: 'refresh-1' })
    keychain.readOnly = true
    await auth.clearNativeTokens()

    // The app comes to the front and looks into storage again.
    await auth.loadNativeTokens()

    expect(auth.hasNativeTokens()).toBe(false)
    expect(auth.nativeSessionUnknown()).toBe(false)
  })

  it('keeps a sign-in that follows a sign-out whose delete is still on its way', async () => {
    vi.useFakeTimers()
    try {
      const auth = await startApp()
      await auth.setNativeTokens({ accessToken: 'old-a', refreshToken: 'old-r' })

      keychain.slowRemoval = 100
      const signedOut = auth.clearNativeTokens()
      const signedIn = auth.setNativeTokens({ accessToken: 'new-a', refreshToken: 'new-r' })
      await vi.advanceTimersByTimeAsync(1000)
      await Promise.all([signedOut, signedIn])

      expect(keychain.items.get(storedKey('syn_native_rt_'))).toBe('new-r')
      expect(keychain.items.get(storedKey('syn_native_at_'))).toBe('new-a')
    } finally {
      vi.useRealTimers()
    }
  })

  it('is signed out, not unknown, when the Keychain answers that there is no item', async () => {
    const auth = await startApp()
    // Loaded after the restart: this is the instance the module talks to.
    const { SecureStorage } = await import('@aparajita/capacitor-secure-storage')
    const getItem = vi.mocked(SecureStorage.getItem)
    // Once per token: an answer that stayed would be given to the tests after this one.
    const noItem = Object.assign(new Error('missing'), { code: 'missingKey' })
    getItem.mockRejectedValueOnce(noItem).mockRejectedValueOnce(noItem)

    await auth.loadNativeTokens()

    expect(getItem).toHaveBeenCalledTimes(2)
    expect(auth.hasNativeTokens()).toBe(false)
    expect(auth.nativeSessionUnknown()).toBe(false)
  })

  it('does not take a stored access token for a session when its refresh token is gone', async () => {
    await (await startApp()).setNativeTokens({ accessToken: 'access-1', refreshToken: 'refresh-1' })
    keychain.items.delete(storedKey('syn_native_rt_'))

    const restarted = await startApp()
    await restarted.loadNativeTokens()

    expect(restarted.hasNativeTokens()).toBe(false)
    expect(restarted.getNativeAccessToken()).toBeNull()
  })

  it('keeps a sign-in that happened while storage was unreadable', async () => {
    await (await startApp()).setNativeTokens({ accessToken: 'old-a', refreshToken: 'old-r' })

    const restarted = await startApp()
    keychain.locked = true
    await restarted.loadNativeTokens()
    await restarted.setNativeTokens({ accessToken: 'new-a', refreshToken: 'new-r' })
    expect(restarted.nativeSessionUnknown()).toBe(false)

    keychain.locked = false
    await restarted.loadNativeTokens()

    expect(restarted.getNativeRefreshToken()).toBe('new-r')
    expect(restarted.getNativeAccessToken()).toBe('new-a')
  })

  it('writes a token again when its first write failed', async () => {
    const auth = await startApp()
    keychain.readOnly = true

    await auth.setNativeTokens({ accessToken: 'access-1', refreshToken: 'refresh-1' })

    // The app works from memory, storage has nothing yet.
    expect(auth.getNativeRefreshToken()).toBe('refresh-1')
    expect(keychain.items.size).toBe(0)

    keychain.readOnly = false
    await auth.saveUnsavedNativeTokens()

    expect(keychain.items.get(storedKey('syn_native_rt_'))).toBe('refresh-1')
    expect(keychain.items.get(storedKey('syn_native_at_'))).toBe('access-1')

    // Nothing is left to repeat.
    keychain.writes = []
    await auth.saveUnsavedNativeTokens()
    expect(keychain.writes).toEqual([])
  })

  it('rewrites an unchanged refresh token once per run, then only the access token', async () => {
    await (await startApp()).setNativeTokens({ accessToken: 'access-1', refreshToken: 'refresh-1' })

    const restarted = await startApp()
    await restarted.loadNativeTokens()
    keychain.writes = []

    // The first refresh of a run moves the item to this build's Keychain option.
    await restarted.setNativeTokens({ accessToken: 'access-2', refreshToken: 'refresh-1' })
    expect(keychain.writes.filter((key) => key.startsWith('syn_native_rt_'))).toHaveLength(1)

    keychain.writes = []
    await restarted.setNativeTokens({ accessToken: 'access-3', refreshToken: 'refresh-1' })
    expect(keychain.writes.filter((key) => key.startsWith('syn_native_rt_'))).toHaveLength(0)
    expect(keychain.items.get(storedKey('syn_native_at_'))).toBe('access-3')
  })

  it('leaves the stored tokens alone when a body carries none', async () => {
    const auth = await startApp()
    await auth.setNativeTokens({ accessToken: 'access-1', refreshToken: 'refresh-1' })

    await auth.setNativeTokens(undefined)
    await auth.setNativeTokens({ accessToken: '', refreshToken: 42 })

    expect(auth.getNativeAccessToken()).toBe('access-1')
    expect(auth.getNativeRefreshToken()).toBe('refresh-1')
  })

  describe('a sign-out whose delete did not reach secure storage', () => {
    /** The note of a sign-out, kept outside secure storage under the server's scope. */
    function signOutNoted(): boolean {
      const scope = storedKeyOfThisTest.slice('syn_native_rt_'.length)
      return null !== localStorage.getItem(`syn_native_so_${scope}`)
    }

    /** Where this test's refresh token is stored: its name carries the server's scope. */
    let storedKeyOfThisTest = ''

    /**
     * A start that finds the note asks for the deletes and does not wait for
     * them. This lets them be answered, so that an app that was "closed" asks
     * storage nothing after the next one has started.
     */
    const deletesAnswered = (): Promise<void> => new Promise((resolve) => setTimeout(resolve, 0))

    afterEach(deletesAnswered)

    async function signedIn() {
      const auth = await startApp()
      await auth.setNativeTokens({ accessToken: 'access-1', refreshToken: 'refresh-1' })
      storedKeyOfThisTest = storedKey('syn_native_rt_')
      return auth
    }

    /** Signed in, then signed out while the Keychain refuses every delete. */
    async function signedOutWithoutDelete() {
      const auth = await signedIn()
      keychain.readOnly = true
      await auth.clearNativeTokens()
      expect(keychain.items.size).toBe(2)
      expect(signOutNoted()).toBe(true)
      return auth
    }

    it('leaves no note when the delete worked', async () => {
      const auth = await signedIn()

      await auth.clearNativeTokens()

      expect(keychain.items.size).toBe(0)
      expect(signOutNoted()).toBe(false)
    })

    it('is still signed out after a restart, and deletes what storage kept', async () => {
      await signedOutWithoutDelete()
      keychain.readOnly = false

      const restarted = await startApp()
      await restarted.loadNativeTokens()

      expect(restarted.hasNativeTokens()).toBe(false)
      expect(restarted.getNativeAccessToken()).toBeNull()
      expect(restarted.nativeSessionUnknown()).toBe(false)
      await vi.waitFor(() => expect(keychain.items.size).toBe(0))
      expect(signOutNoted()).toBe(false)
    })

    it('is signed out behind a lock screen too, not "cannot tell"', async () => {
      await signedOutWithoutDelete()

      const restarted = await startApp()
      keychain.refused = true
      show('hidden')
      await restarted.loadNativeTokens()

      expect(restarted.hasNativeTokens()).toBe(false)
      expect(restarted.nativeSessionUnknown()).toBe(false)
    })

    it('stays signed out over every restart until the delete works', async () => {
      await signedOutWithoutDelete()

      for (const restart of [1, 2]) {
        const restarted = await startApp()
        await restarted.loadNativeTokens()
        await deletesAnswered()
        // The app comes to the front and repeats the deletes that failed.
        await restarted.saveUnsavedNativeTokens()
        expect(restarted.hasNativeTokens(), `restart ${restart}`).toBe(false)
        expect(keychain.items.size, `restart ${restart}`).toBe(2)
        expect(signOutNoted(), `restart ${restart}`).toBe(true)
      }

      // The next start meets a Keychain that answers again.
      keychain.readOnly = false
      const restarted = await startApp()
      await restarted.loadNativeTokens()

      expect(restarted.hasNativeTokens()).toBe(false)
      await vi.waitFor(() => expect(keychain.items.size).toBe(0))
      expect(signOutNoted()).toBe(false)
    })

    it('keeps the sign-in that follows, over a restart', async () => {
      const auth = await signedOutWithoutDelete()
      keychain.readOnly = false
      await auth.setNativeTokens({ accessToken: 'access-2', refreshToken: 'refresh-2' })

      const restarted = await startApp()
      await restarted.loadNativeTokens()

      expect(restarted.getNativeRefreshToken()).toBe('refresh-2')
      expect(restarted.getNativeAccessToken()).toBe('access-2')
      expect(signOutNoted()).toBe(false)
    })

    it('signs nobody in with the session before when the next sign-in was not stored either', async () => {
      const auth = await signedOutWithoutDelete()
      // Someone else signs in; the Keychain still refuses, so storage keeps the old tokens.
      await auth.setNativeTokens({ accessToken: 'access-2', refreshToken: 'refresh-2' })
      expect(auth.getNativeRefreshToken()).toBe('refresh-2')
      expect(keychain.items.get(storedKey('syn_native_rt_'))).toBe('refresh-1')

      keychain.readOnly = false
      const restarted = await startApp()
      await restarted.loadNativeTokens()

      expect(restarted.hasNativeTokens()).toBe(false)
      await vi.waitFor(() => expect(keychain.items.size).toBe(0))
    })

    it("does not bring a server's tokens back when clearing every server failed", async () => {
      const auth = await signedIn()
      keychain.readOnly = true
      await auth.clearAllNativeTokens()
      expect(keychain.items.size).toBe(2)
      expect(signOutNoted()).toBe(true)

      keychain.readOnly = false
      const restarted = await startApp()
      await restarted.loadNativeTokens()

      expect(restarted.hasNativeTokens()).toBe(false)
      await vi.waitFor(() => expect(keychain.items.size).toBe(0))
    })

    it('leaves no note after clearing every server', async () => {
      const auth = await signedIn()

      await auth.clearAllNativeTokens()

      expect(keychain.items.size).toBe(0)
      expect(signOutNoted()).toBe(false)
    })

    it('goes on without the note when localStorage refuses it', async () => {
      const auth = await signedIn()
      const refuse = vi.spyOn(localStorage, 'setItem').mockImplementation(() => {
        throw new DOMException('The quota has been exceeded', 'QuotaExceededError')
      })
      try {
        await auth.clearNativeTokens()

        expect(refuse).toHaveBeenCalled()
        expect(auth.hasNativeTokens()).toBe(false)
        expect(keychain.items.size).toBe(0)
        expect(signOutNoted()).toBe(false)
      } finally {
        refuse.mockRestore()
      }
    })
  })

  it('empties secure storage on sign-out, and repeats a delete that failed', async () => {
    const auth = await startApp()
    await auth.setNativeTokens({ accessToken: 'access-1', refreshToken: 'refresh-1' })

    keychain.readOnly = true
    await auth.clearNativeTokens()

    expect(auth.hasNativeTokens()).toBe(false)
    expect(keychain.items.size).toBe(2)

    keychain.readOnly = false
    await auth.saveUnsavedNativeTokens()

    expect(keychain.items.size).toBe(0)
  })
})
