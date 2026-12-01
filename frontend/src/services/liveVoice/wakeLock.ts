/**
 * Keeps the screen on while a call runs. A phone that locks its screen
 * stops the page, and the call with it. The browser drops the lock when
 * the page is hidden, so it is asked for again when the page comes back.
 * A browser without the API changes nothing.
 */
export function keepScreenAwake(): () => void {
  const wakeLock = typeof navigator === 'undefined' ? undefined : navigator.wakeLock
  if (!wakeLock) return () => undefined
  let sentinel: WakeLockSentinel | null = null
  let released = false
  let asking = false

  const request = () => {
    if (released || asking || document.visibilityState !== 'visible') return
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

  document.addEventListener('visibilitychange', request)
  request()

  return () => {
    if (released) return
    released = true
    document.removeEventListener('visibilitychange', request)
    void sentinel?.release().catch(() => undefined)
    sentinel = null
  }
}
