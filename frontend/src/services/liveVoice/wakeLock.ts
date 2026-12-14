import { isNativeApp } from '@/services/api/nativeRuntime'

/**
 * Keeps the screen on while a call runs. A phone that locks its screen
 * stops the page, and the call with it.
 *
 * The browser lock is asked for again when the page comes back, because
 * the browser drops it while the page is hidden. The installed app also
 * turns the system idle timer off, which is what stops the phone's own
 * auto-lock during a voice call. A browser without the API, or an app
 * build that does not include the native plugin yet, changes nothing.
 */
export function keepScreenAwake(): () => void {
  const wakeLock = typeof navigator === 'undefined' ? undefined : navigator.wakeLock
  const native = nativeShell()
  if (!wakeLock && !native) return () => undefined
  let sentinel: WakeLockSentinel | null = null
  let released = false
  let asking = false
  let nativeHeld = false

  const request = () => {
    if (!wakeLock || released || asking || document.visibilityState !== 'visible') return
    if (sentinel && !sentinel.released) return
    asking = true
    wakeLock
      .request('screen')
      .then((next) => {
        if (released) void next.release().catch(() => undefined)
        else sentinel = next
      })
      .catch(() => undefined)
      .finally(() => {
        asking = false
      })
  }

  const requestNative = () => {
    if (!native || released) return
    void import('@capacitor-community/keep-awake')
      .then(({ KeepAwake }) => KeepAwake.keepAwake())
      .then(() => {
        if (!released) {
          nativeHeld = true
          return undefined
        }
        return import('@capacitor-community/keep-awake').then(({ KeepAwake }) =>
          KeepAwake.allowSleep()
        )
      })
      .catch(() => undefined)
  }

  if (wakeLock) document.addEventListener('visibilitychange', request)
  request()
  requestNative()

  return () => {
    if (released) return
    released = true
    if (wakeLock) document.removeEventListener('visibilitychange', request)
    void sentinel?.release().catch(() => undefined)
    sentinel = null
    if (!nativeHeld) return
    nativeHeld = false
    void import('@capacitor-community/keep-awake')
      .then(({ KeepAwake }) => KeepAwake.allowSleep())
      .catch(() => undefined)
  }
}

function nativeShell(): boolean {
  if (typeof navigator === 'undefined' || typeof navigator.userAgent !== 'string') return false
  return isNativeApp()
}
