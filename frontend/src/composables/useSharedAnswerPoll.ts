import { onUnmounted } from 'vue'

/**
 * Waits between two reads of a shared chat whose answer is still being
 * written, in milliseconds. The last wait repeats.
 */
export const SHARED_ANSWER_POLL_DELAYS_MS = [3_000, 5_000, 10_000, 20_000] as const

/**
 * The server settles a turn that was left behind after 30 minutes, so a
 * reader who keeps the page open longer is not kept waiting.
 */
export const SHARED_ANSWER_POLL_LIMIT_MS = 31 * 60 * 1000

/**
 * Reads a shared chat again while its answer is still being written, so the
 * reader sees the answer once it is done without reloading the page.
 *
 * `read` loads the chat into the page and says whether it is still answering.
 * A read that fails leaves the page as it is; the next one tries again.
 */
export function useSharedAnswerPoll(read: () => Promise<boolean>) {
  let timer: ReturnType<typeof setTimeout> | null = null
  let startedAt: number | null = null
  let reads = 0
  let stopped = false

  function stop() {
    stopped = true
    if (timer !== null) {
      clearTimeout(timer)
      timer = null
    }
  }

  function readLater() {
    if (stopped || timer !== null) return
    if (startedAt !== null && Date.now() - startedAt >= SHARED_ANSWER_POLL_LIMIT_MS) return

    const delays = SHARED_ANSWER_POLL_DELAYS_MS
    const delay = delays[Math.min(reads, delays.length - 1)]
    reads += 1
    timer = setTimeout(async () => {
      timer = null
      let answering = true
      try {
        answering = await read()
      } catch {
        // Keep what the page shows; the next read tries again.
      }
      if (answering) readLater()
    }, delay)
  }

  /** After the first read: keep reading while the chat is still answering. */
  function follow(answering: boolean) {
    if (!answering) return
    startedAt ??= Date.now()
    readLater()
  }

  onUnmounted(stop)

  return { follow, stop }
}
