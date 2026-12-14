import { onUnmounted, ref } from 'vue'

/**
 * Waits between two reads of a shared chat whose answer is still being
 * written, in milliseconds. The last wait repeats.
 */
export const SHARED_ANSWER_POLL_DELAYS_MS = [3_000, 5_000, 10_000, 20_000] as const

/**
 * The server settles most turns left behind after 30 minutes. Past that the
 * page stops asking by itself and lets the reader ask again
 * ({@link useSharedAnswerPoll} `stalled`), because a chat run that waits for
 * its person has no deadline.
 */
export const SHARED_ANSWER_POLL_LIMIT_MS = 31 * 60 * 1000

/**
 * A read that has not finished by then is given up, so a request or a body
 * that stalls cannot hold the page before {@link SHARED_ANSWER_POLL_LIMIT_MS}.
 */
export const SHARED_ANSWER_READ_TIMEOUT_MS = 15_000

/** Settles with an error when `signal` aborts. */
function whenAborted(signal: AbortSignal): Promise<never> {
  return new Promise((_resolve, reject) => {
    signal.addEventListener('abort', () => reject(new Error('Shared chat read gave up')), {
      once: true,
    })
  })
}

/**
 * Reads a shared chat again while its answer is still being written, so the
 * reader sees the answer once it is done without reloading the page.
 *
 * `read` loads the chat into the page and says whether it is still answering.
 * It gets a signal that aborts when the read takes longer than
 * {@link SHARED_ANSWER_READ_TIMEOUT_MS} or the page goes away. A read that
 * fails or is given up leaves the page as it is; the next one tries again.
 */
export function useSharedAnswerPoll(read: (signal: AbortSignal) => Promise<boolean>) {
  /** The page stopped asking by itself while the answer was still unfinished. */
  const stalled = ref(false)
  let timer: ReturnType<typeof setTimeout> | null = null
  let startedAt: number | null = null
  let reads = 0
  let stopped = false
  let inFlight: AbortController | null = null

  function stop() {
    stopped = true
    if (timer !== null) {
      clearTimeout(timer)
      timer = null
    }
    inFlight?.abort()
  }

  function readLater() {
    if (stopped || timer !== null) return
    if (startedAt !== null && Date.now() - startedAt >= SHARED_ANSWER_POLL_LIMIT_MS) {
      stalled.value = true
      return
    }

    const delays = SHARED_ANSWER_POLL_DELAYS_MS
    const delay = delays[Math.min(reads, delays.length - 1)]
    reads += 1
    timer = setTimeout(async () => {
      timer = null
      if (await readNow()) readLater()
    }, delay)
  }

  async function readNow(): Promise<boolean> {
    const controller = new AbortController()
    inFlight = controller
    const deadline = setTimeout(() => controller.abort(), SHARED_ANSWER_READ_TIMEOUT_MS)
    try {
      // The race returns even from a read that does not listen to the signal.
      return await Promise.race([read(controller.signal), whenAborted(controller.signal)])
    } catch {
      // Keep what the page shows; the next read tries again.
      return true
    } finally {
      clearTimeout(deadline)
      if (inFlight === controller) inFlight = null
    }
  }

  /** After the first read: keep reading while the chat is still answering. */
  function follow(answering: boolean) {
    if (!answering) return
    startedAt ??= Date.now()
    readLater()
  }

  /** The reader asks again after the page stopped: read now, then a fresh round. */
  async function checkAgain() {
    if (stopped || timer !== null || inFlight !== null) return
    stalled.value = false
    startedAt = Date.now()
    reads = 0
    if (await readNow()) readLater()
  }

  onUnmounted(stop)

  return { follow, checkAgain, stalled, stop }
}
