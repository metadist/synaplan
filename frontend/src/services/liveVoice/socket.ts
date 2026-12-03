/** How often the client asks the relay whether it is still there. */
export const HEARTBEAT_MS = 5_000

/** Unanswered questions in a row before the call counts as lost. */
export const HEARTBEAT_MISSES = 3

const OPEN = 1

/** Resolves once the socket is open; a refused or aborted dial rejects. */
export function whenSocketOpen(socket: WebSocket, signal?: AbortSignal): Promise<void> {
  return new Promise<void>((resolve, reject) => {
    if (signal?.aborted) {
      reject(new DOMException('The operation was aborted.', 'AbortError'))
      return
    }
    socket.onopen = () => resolve()
    socket.onerror = () => reject(new Error('socket'))
  })
}

function offersHeartbeat(raw: string): boolean {
  try {
    const message = JSON.parse(raw) as { type?: string; heartbeat?: boolean }
    return message.type === 'ready' && message.heartbeat === true
  } catch {
    return false
  }
}

/**
 * A network switch or a dropped NAT entry leaves a socket open without a
 * close event, and the call then listens to nobody. The client asks the
 * relay with a small JSON ping and counts the questions nothing answered;
 * any frame from the relay counts as an answer.
 *
 * Misses are counted per tick, not by the clock: a hidden page runs its
 * timers late, and a late timer is not a lost connection. The pings start
 * only after the relay said it answers them, so an older relay keeps its
 * calls.
 */
export function watchHeartbeat(
  socket: WebSocket,
  onDead: () => void,
  intervalMs: number = HEARTBEAT_MS
): () => void {
  let timer: ReturnType<typeof setInterval> | undefined
  let missed = 0

  const beat = () => {
    if (socket.readyState !== OPEN) return
    if (missed >= HEARTBEAT_MISSES) {
      stop()
      onDead()
      return
    }
    missed += 1
    socket.send('{"type":"ping"}')
  }
  const onMessage = (event: MessageEvent) => {
    missed = 0
    if (timer !== undefined || typeof event.data !== 'string') return
    if (offersHeartbeat(event.data)) timer = setInterval(beat, intervalMs)
  }
  function stop() {
    clearInterval(timer)
    timer = undefined
    socket.removeEventListener('message', onMessage)
    socket.removeEventListener('close', stop)
  }

  socket.addEventListener('message', onMessage)
  socket.addEventListener('close', stop)
  return stop
}
