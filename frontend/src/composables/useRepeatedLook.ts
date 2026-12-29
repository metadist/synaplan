import { onBeforeUnmount, onMounted } from 'vue'

/** The first pause after a look that failed; it doubles from there. */
const FAILED_MS = 5000
const FAILED_MAX_MS = 30000

export interface RepeatedLookOptions {
  /** Whether there is anything to look at. */
  wanted: () => boolean
  /** One look; returns how long to wait for the next one, in milliseconds. */
  look: () => Promise<number>
  /** The tab is on screen again. */
  onReturn: () => void
}

/**
 * Looks at something on the server again and again while this page is open,
 * on screen and online. It holds no connection. One look runs at a time, and
 * after failed ones the pauses grow.
 */
export function useRepeatedLook(options: RepeatedLookOptions) {
  let timer: ReturnType<typeof setTimeout> | null = null
  let looking = false
  let lookAgain = false
  let failures = 0
  let mounted = false

  const mayLook = (): boolean =>
    mounted &&
    options.wanted() &&
    document.visibilityState !== 'hidden' &&
    navigator.onLine !== false

  function stop(): void {
    if (timer !== null) clearTimeout(timer)
    timer = null
  }

  function lookIn(ms: number): void {
    stop()
    if (mayLook()) timer = setTimeout(() => void look(), ms)
  }

  async function look(): Promise<void> {
    if (looking) {
      lookAgain = true
      return
    }
    if (!mayLook()) return
    stop()
    looking = true
    let pause: number
    try {
      pause = await options.look()
      failures = 0
    } catch {
      pause = Math.min(FAILED_MAX_MS, FAILED_MS * 2 ** failures)
      failures++
    }
    looking = false
    const now = lookAgain
    lookAgain = false
    lookIn(now ? 0 : pause)
  }

  function lookNow(): void {
    failures = 0
    void look()
  }

  function onVisibility(): void {
    if (document.visibilityState === 'hidden') {
      stop()
    } else if (options.wanted()) {
      options.onReturn()
      lookNow()
    }
  }

  onMounted(() => {
    mounted = true
    document.addEventListener('visibilitychange', onVisibility)
    window.addEventListener('online', lookNow)
    lookNow()
  })
  onBeforeUnmount(() => {
    mounted = false
    stop()
    document.removeEventListener('visibilitychange', onVisibility)
    window.removeEventListener('online', lookNow)
  })

  return { lookNow, stop }
}
