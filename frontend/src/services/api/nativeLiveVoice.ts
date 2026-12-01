/**
 * MOBILE-APP SEAM: the store binary exposes `window.SynaplanLiveVoice` from
 * the app-owned bootstrap (`synaplan-apps`). That flag is true only when the
 * binary registers the live-voice plugin. Older binaries omit it, so the
 * button stays hidden. The plain web build never loads the bootstrap.
 */

interface NativeLiveVoiceApi {
  isAvailable: () => boolean
  setCallActive?: (active: boolean) => void
}

/** True when this binary can show the live-conversation button. */
export function hasNativeLiveVoice(): boolean {
  const api = (globalThis as { SynaplanLiveVoice?: unknown }).SynaplanLiveVoice
  if (
    !api ||
    'object' !== typeof api ||
    'function' !== typeof (api as NativeLiveVoiceApi).isAvailable
  ) {
    return false
  }
  try {
    return true === (api as NativeLiveVoiceApi).isAvailable()
  } catch {
    return false
  }
}

/**
 * MOBILE-APP SEAM: tells the binary that a live call runs, or that it is
 * over. The binary decides what that means for it, such as keeping the
 * microphone while the app is in the background and not swapping the web
 * bundle under a running call. A binary without the hook, and the plain web
 * build, ignore it. A failing bridge never reaches the call.
 */
export function setNativeLiveCall(active: boolean): void {
  const api = (globalThis as { SynaplanLiveVoice?: unknown }).SynaplanLiveVoice
  if (!api || 'object' !== typeof api) return
  const hook = (api as NativeLiveVoiceApi).setCallActive
  if ('function' !== typeof hook) return
  try {
    hook.call(api, active)
  } catch {
    // The call goes on without the binary's help.
  }
}
