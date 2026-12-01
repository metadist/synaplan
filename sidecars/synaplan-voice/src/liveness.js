export const PING_INTERVAL_MS = 15_000

/** The client asks at most this often; a faster ping gets no answer. */
export const PONG_GAP_MS = 500

/**
 * Protocol pings on one socket. A peer that answered a ping and then lets a
 * whole interval pass without the next answer is gone: the socket is
 * terminated, and its close event ends the call. A network switch or a
 * dropped NAT entry leaves a socket open on both ends without a close frame,
 * and nothing else notices.
 *
 * A peer that never answers a ping is left alone, so an endpoint without
 * pong support does not lose its calls.
 */
export function watchSocket(socket, { intervalMs = PING_INTERVAL_MS, onDead } = {}) {
  if (!socket || typeof socket.ping !== 'function' || !(intervalMs > 0)) return () => {}
  let answers = false
  let waiting = false
  let timer = null

  const onPong = () => {
    answers = true
    waiting = false
  }
  const stop = () => {
    clearInterval(timer)
    timer = null
    socket.off?.('pong', onPong)
    socket.off?.('close', stop)
  }

  timer = setInterval(() => {
    if (socket.readyState !== 1) return
    if (answers && waiting) {
      stop()
      onDead?.()
      socket.terminate?.()
      return
    }
    waiting = true
    try {
      socket.ping()
    } catch {
      // The socket closed between the check and the ping. Its close event follows.
    }
  }, intervalMs)
  timer.unref?.()
  socket.on('pong', onPong)
  socket.on('close', stop)
  return stop
}

/**
 * The same watch on a provider socket. A provider that stops answering is
 * reported as an error, which ends the call with a reason instead of
 * leaving it listening to nobody.
 */
export function watchProvider(socket, onError, intervalMs = PING_INTERVAL_MS) {
  return watchSocket(socket, {
    intervalMs,
    onDead: () => {
      const error = new Error('provider_unresponsive')
      error.code = 'provider_unresponsive'
      onError(error)
    },
  })
}

/**
 * Answers the client's own heartbeat. A browser cannot see protocol pings,
 * so it sends a JSON ping and counts the answers. One answer per PONG_GAP_MS
 * is enough for that, and a flood of pings earns nothing more.
 */
export function createPonger(send, { gapMs = PONG_GAP_MS, now = () => Date.now() } = {}) {
  let lastAt = Number.NEGATIVE_INFINITY
  return () => {
    const at = now()
    if (at - lastAt < gapMs) return
    lastAt = at
    send({ type: 'pong' })
  }
}
