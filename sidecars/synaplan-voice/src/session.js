import { CALLER_HOLD_MS, createCallerTurn } from './callerTurn.js'
import { createSpokenReply } from './spokenReply.js'
import { createLiveSideband } from './adapters/openai.js'
import { createArtifactWatch } from './announce.js'
import { createOpenAiRealtimeAdapter } from './adapters/realtime.js'
import { sign } from './hmac.js'
import { createPonger, PING_INTERVAL_MS, watchSocket } from './liveness.js'
import { createMuteTail, MUTE_TAIL_MS } from './mute.js'
import { readTypedTurn, typedResult } from './typedTurn.js'
import { exchangeSdp } from './webrtc.js'

export const AUDIO_BUFFER_LIMIT = 1_000_000

export const CARPLAY_RECONNECT_MS = 20_000

/** CarPlay holds the provider across a short tunnel drop. Every other client closes at once. */
export function disconnectPlan(client) {
  return client === 'carplay' ? 'park' : 'close'
}

const parkedSessions = new Map()

/** One provider socket per session. A second ticket for a live session is refused. */
const activeSessions = new Set()

export const CALLBACK_TIMEOUT_MS = 10_000

/** A delegated question can run a whole chat turn or start a render. */
export const DELEGATE_TIMEOUT_MS = 90_000

export const NDJSON = 'application/x-ndjson'

/**
 * Reads an answer that arrives as one JSON object per line. Every line is
 * handed on as soon as it is complete; a broken line is skipped.
 */
export async function readJsonLines(body, onLine) {
  const decoder = new TextDecoder()
  let buffered = ''
  const take = (line) => {
    if (line.trim() === '') return
    try {
      onLine(JSON.parse(line))
    } catch {
      // A broken line must not end the answer.
    }
  }
  for await (const chunk of body) {
    buffered += decoder.decode(chunk, { stream: true })
    let end = buffered.indexOf('\n')
    while (end !== -1) {
      take(buffered.slice(0, end))
      buffered = buffered.slice(end + 1)
      end = buffered.indexOf('\n')
    }
  }
  take(buffered + decoder.decode())
}

export function shouldDropAudio(bufferedAmount, limit = AUDIO_BUFFER_LIMIT) {
  return bufferedAmount > limit
}

export const TRANSCRIPT_ATTEMPTS = 3

/** How long a closing call waits for the provider's last usage report. */
export const FINAL_USAGE_WAIT_MS = 2000

/**
 * Posts one transcript until it is stored. A deadlock between the question
 * and the answer returns 500 and drops the sentence unless it is sent again.
 */
export async function postUntilStored(send, { attempts = TRANSCRIPT_ATTEMPTS, delay = async () => {} } = {}) {
  let result
  for (let attempt = 1; attempt <= attempts; attempt++) {
    try {
      result = await send()
    } catch (error) {
      if (attempt === attempts) throw error
      await delay(attempt)
      continue
    }
    if (!result || result.status < 500 || attempt === attempts) return result
    await delay(attempt)
  }
  return result
}

/** The spoken answer's models and cost, once the transcript has been stored. */
export function replyFrame(role, json) {
  if (role !== 'assistant' || !json || typeof json.details !== 'object' || json.details === null) return null
  return { type: 'reply', details: json.details }
}

/** The saved chat row, so the browser can show the actions under that bubble. */
export function storedFrame(role, json, text) {
  const messageId = json?.messageId
  if (role !== 'user' && role !== 'assistant') return null
  if (!Number.isInteger(messageId) || messageId <= 0) return null
  if (typeof text !== 'string' || text.trim() === '') return null
  return { type: 'stored', role, messageId, text }
}

/** What Synaplan is told about a typed message besides its text. */
export function typedBody(typed) {
  return {
    typed: true,
    fileIds: typed.fileIds,
    ...(typed.quote ? { quote: typed.quote } : {}),
    ...(typed.folder ? { folder: typed.folder } : {}),
  }
}

/** The chat row a typed message became. It may hold files and no text. */
export function typedStoredFrame(json, id) {
  const messageId = json?.messageId
  if (!Number.isInteger(messageId) || messageId <= 0) return null
  return { type: 'text_stored', id: String(id ?? ''), messageId }
}

/** A picture, video, audio or document Synaplan made, so the chat can show it. */
export function artifactFrame(json) {
  const artifact = json?.artifact
  if (!artifact || typeof artifact !== 'object' || Array.isArray(artifact)) return null
  if (typeof artifact.type !== 'string' || typeof artifact.state !== 'string') return null
  return { type: 'artifact', artifact }
}

/**
 * One client socket. Redeems the ticket, opens the provider, and relays PCM.
 * Logs carry ids and reasons only — never audio and never transcript text.
 */
export function handleConnection(socket, request, deps) {
  const url = new URL(request.url ?? '/', 'http://localhost')
  const ticket = url.searchParams.get('ticket') ?? ''
  const origin = request.headers?.origin ?? request.headers?.Origin
  if (!originAllowed(origin, deps.allowedOrigins)) {
    socket.close(4403)
    return
  }
  if (!looksLikeTicket(ticket)) {
    socket.close(4401)
    return
  }

  let adapter = null
  let direct = false
  let wantOffer = false
  let offerResolve = null
  const offerPromise = new Promise((resolve) => { offerResolve = resolve })
  let sessionId = null
  let provider = ''
  let clientName = ''
  let ended = false
  let muted = false
  let dropping = false
  let dropped = 0
  let meter = emptyMeter()
  let standbyMs = 0
  let pausedAt = null
  let startedAt = Date.now()
  let lastAudioAt = Date.now()
  let tickTimer = null
  let idleTimer = null
  let wrapTimer = null
  let parkTimer = null
  let muteTail = null
  let clientSocket = socket
  let lastConfig = null
  let adopted = false
  let providerClosed = false
  let onProviderClosed = null
  const openTurn = new Map()
  const tickMs = Number(deps.tickSeconds ?? 15) * 1000
  const idleMs = Number(deps.idleSeconds ?? 120) * 1000
  const finalUsageMs = Number(deps.finalUsageMs ?? FINAL_USAGE_WAIT_MS)

  const log = (fields) => {
    deps.log?.({ sessionId, provider, ...fields })
  }

  const send = (payload) => {
    if (clientSocket && clientSocket.readyState === 1) clientSocket.send(JSON.stringify(payload))
  }

  const pong = createPonger(send)
  const pingMs = Number(deps.pingMs ?? PING_INTERVAL_MS)
  // A client that stopped answering is closed here; the close event ends
  // the call, or parks it for a CarPlay reconnect.
  const watchClient = (next) => watchSocket(next, {
    intervalMs: pingMs,
    onDead: () => log({ event: 'client_unresponsive' }),
  })
  // Sent with every ready frame: this gateway answers the client's ping.
  const readyFrame = (config) => ({
    type: 'ready',
    audio: config?.audio,
    allowedSeconds: config?.allowedSeconds,
    heartbeat: true,
  })

  const post = async (path, payload, timeoutMs = CALLBACK_TIMEOUT_MS, onLine = null) => {
    const body = JSON.stringify(payload)
    const { timestamp, signature } = sign(deps.secret, 'POST', path, body)
    const response = await deps.fetch(`${deps.synaplanUrl}${path}`, {
      method: 'POST',
      headers: {
        'content-type': 'application/json',
        'x-voice-timestamp': timestamp,
        'x-voice-signature': signature,
      },
      body,
      signal: AbortSignal.timeout(timeoutMs),
    })
    if (onLine && response.body && String(response.headers?.get?.('content-type') ?? '').includes(NDJSON)) {
      let done = {}
      await readJsonLines(response.body, (line) => {
        if (line?.type === 'done') done = line
        else onLine(line)
      })
      return { status: response.status, json: done }
    }
    const text = await response.text()
    let json = {}
    if (text) {
      try {
        json = JSON.parse(text)
      } catch {
        json = {}
      }
    }
    return { status: response.status, json }
  }

  const saving = new Set()

  const usagePayload = () => {
    const payload = { ...meter }
    const standby = (standbyMs + (pausedAt === null ? 0 : Date.now() - pausedAt)) / 1000
    // OpenAI's seconds leave the paused stretches out; the wall clock does not.
    if (!(payload.seconds > 0)) payload.seconds = Math.max(0, (Date.now() - startedAt) / 1000 - standby)
    payload.standbySeconds = standby
    return payload
  }

  // GPT-Live standby: the seconds while inference is paused are billed at
  // the lower rate. A second pause without a resume in between means the
  // resume was missed, so the time since the first pause was active; a
  // transcript means inference is running. Both err towards the active rate.
  const setStandby = (paused) => {
    const now = Date.now()
    if (paused) {
      pausedAt = now
      return
    }
    if (pausedAt !== null) standbyMs += now - pausedAt
    pausedAt = null
  }

  const storeTurn = (role, text) => {
    if (!sessionId || !role || !text) return Promise.resolve()
    const job = postUntilStored(() => post(`/internal/voice/sessions/${sessionId}/transcript`, {
      turns: [{ role, text, startMs: 0, endMs: 0 }],
      meter: usagePayload(),
    }), {
      delay: (attempt) => new Promise((resolve) => setTimeout(resolve, 40 * attempt)),
    }).then((result) => {
      if (!result || result.status >= 400) {
        log({ event: 'transcript_callback_failed', status: result?.status })
        return
      }
      const stored = storedFrame(role, result.json, text)
      if (stored) send(stored)
      const frame = replyFrame(role, result.json)
      if (frame) send(frame)
    }).catch(() => log({ event: 'transcript_callback_failed' }))
    saving.add(job)
    void job.finally(() => saving.delete(job))
    return job
  }

  // One message per caller turn: pauses do not split what they say.
  const callerTurn = createCallerTurn({
    emit: (turn) => {
      send({ type: 'transcript', ...turn })
      if (ended) return
      if (turn.final) openTurn.delete(turn.role)
      else openTurn.set(turn.role, turn.text)
    },
    store: (role, text) => {
      if (!ended) void storeTurn(role, text)
    },
    holdMs: Number(deps.callerHoldMs ?? CALLER_HOLD_MS),
  })

  // The chat gets the answer, not the sentences that bridge the wait for it.
  const spoken = createSpokenReply({
    pass: (turn) => callerTurn.turn(turn),
    retract: () => {
      send({ type: 'transcript', role: 'assistant', text: '', final: true })
      openTurn.delete('assistant')
      callerTurn.dropped()
    },
    ...(deps.preambleHoldMs === undefined ? {} : { holdMs: Number(deps.preambleHoldMs) }),
  })

  const finish = async (reason) => {
    if (ended) return
    spoken.end()
    ended = true
    clearInterval(tickTimer)
    clearInterval(idleTimer)
    clearTimeout(wrapTimer)
    clearTimeout(parkTimer)
    muteTail?.stop()
    callerTurn.end()
    for (const [role, text] of openTurn) void storeTurn(role, text)
    openTurn.clear()
    while (saving.size > 0) await Promise.all([...saving])
    if (sessionId) {
      parkedSessions.delete(sessionId)
      activeSessions.delete(sessionId)
    }
    const latencyMs = Date.now() - startedAt
    const gone = new Promise((resolve) => { onProviderClosed = resolve })
    try {
      await adapter?.close()
    } catch {
      // The provider socket is already gone. The usage row still has to close.
    }
    // OpenAI reports the last seconds with session.closed, after our close.
    // Without this wait the final stretch of the call is never billed.
    if (adapter && !providerClosed) {
      await Promise.race([gone, new Promise((resolve) => setTimeout(resolve, finalUsageMs))])
    }
    try {
      await post(`/internal/voice/sessions/${sessionId}/closed`, { reason, meter: usagePayload(), latencyMs })
    } catch {
      log({ event: 'close_callback_failed', reason })
    }
    const final = usagePayload()
    log({ event: 'closed', reason, dropped, seconds: final.seconds, standbySeconds: final.standbySeconds, wallSeconds: latencyMs / 1000 })
    send({ type: 'ended', reason })
    if (clientSocket && clientSocket.readyState === 1) clientSocket.close(1000)
  }

  const applyDecision = (decision) => {
    if (!decision || typeof decision !== 'object') return
    if (decision.action === 'warn') send({ type: 'warn', secondsLeft: decision.allowedSeconds })
    if (decision.action === 'wrap_up' && !wrapTimer) {
      dropping = true
      send({ type: 'wrap_up' })
      wrapTimer = setTimeout(() => { void finish(decision.reason || 'limit_budget') }, 8000)
    }
    if (decision.action === 'stop') void finish(decision.reason || 'limit_budget')
  }

  const reportUsage = async () => {
    if (!sessionId || ended) return
    const payload = usagePayload()
    try {
      const result = await post(`/internal/voice/sessions/${sessionId}/usage`, { meter: payload })
      if (result.status === 404) {
        void finish('network_lost')
        return
      }
      send({ type: 'usage', seconds: payload.seconds, secondsLeft: result.json.allowedSeconds })
      const frame = replyFrame('assistant', result.json)
      if (frame) send(frame)
      applyDecision(result.json)
    } catch {
      log({ event: 'usage_callback_failed' })
    }
  }

  const watchArtifact = createArtifactWatch({
    check: async (messageId) => (await post(`/internal/voice/sessions/${sessionId}/artifacts/${messageId}`, {})).json,
    announce: (text) => {
      if (!adapter?.announce) return
      adapter.announce(text)
      log({ event: 'artifact_announced' })
    },
    isOver: () => ended,
    pollMs: deps.artifactPollMs,
    shownWaitMs: deps.artifactShownWaitMs,
  })

  /**
   * `say` takes each finished sentence while Synaplan still writes the
   * answer; `reply` then gets only what is left. An adapter that can take
   * one reply only leaves `say` out and gets the whole answer. `typed`
   * carries the files of a message the person typed into the call.
   */
  const ask = async (question, reply, say = null, typed = null) => {
    let text = ''
    let spoke = false
    let made = false
    try {
      const result = await post(
        `/internal/voice/sessions/${sessionId}/delegate`,
        { question, ...(say ? { stream: true } : {}), ...(typed ? typedBody(typed) : {}) },
        DELEGATE_TIMEOUT_MS,
        say ? (line) => {
          if (line?.type !== 'say' || typeof line.text !== 'string' || line.text === '') return
          spoke = true
          spoken.answered()
          say(line.text)
        } : null,
      )
      const frame = artifactFrame(result.json)
      const stored = typed ? typedStoredFrame(result.json, typed.id) : null
      if (stored) send(stored)
      if (frame) send(frame)
      text = String(result.json.text ?? '')
      if (frame) watchArtifact(frame.artifact)
      made = frame !== null
    } catch {
      log({ event: 'delegate_failed' })
    }
    spoken.answered(made)
    reply(text)
    // No answer means nothing is spoken, so no audio moves the client on
    // from "thinking". The call is listening again. An answer that was
    // already said sentence by sentence leaves nothing for the end.
    if (text.trim() === '' && !spoke && !ended) send({ type: 'state', state: 'listening' })
  }

  let typing = false

  /**
   * A message the person typed into the call, with the files they attached.
   * Synaplan answers it like a spoken question and the voice says the
   * answer. One typed message is answered at a time; the next one is
   * refused until then, so a held Enter key cannot start a row of turns.
   */
  const typedTurn = (message) => {
    const turn = readTypedTurn(message)
    const refused = turn.error ?? (typing || dropping ? 'busy' : null)
    send(typedResult(turn.id, refused))
    if (refused) return
    typing = true
    lastAudioAt = Date.now()
    callerTurn.asked()
    spoken.asked()
    send({ type: 'state', state: 'thinking' })
    void ask(turn.text, (text) => {
      if (text.trim() === '' || ended) return
      if (adapter.speak) {
        adapter.speak(text)
        return
      }
      // This provider cannot be handed a sentence to say: the answer is written.
      callerTurn.turn({ role: 'assistant', text, final: true, answer: true })
      send({ type: 'state', state: 'listening' })
    }, null, turn).finally(() => {
      typing = false
      if (!ended) send({ type: 'text_done', id: turn.id })
    })
  }

  void (async () => {
    let redeemed
    try {
      redeemed = await post('/internal/voice/tickets/redeem', { ticket })
    } catch {
      socket.close(1011)
      return
    }
    if (redeemed.status !== 200) {
      socket.close(4401)
      return
    }
    const config = redeemed.json
    sessionId = config.sessionId
    provider = String(config.provider ?? '')
    clientName = String(config.client ?? '')
    direct = config.transport === 'webrtc'
    lastConfig = config
    const waiting = parkedSessions.get(sessionId)
    if (waiting) {
      adopted = true
      if (socket.readyState === 1) waiting.adopt(socket)
      return
    }
    if (activeSessions.has(sessionId)) {
      adopted = true
      socket.close(4409)
      log({ event: 'duplicate_socket_refused' })
      return
    }
    activeSessions.add(sessionId)
    if (socket.readyState !== 1) {
      await finish('network_lost')
      return
    }
    startedAt = Date.now()
    lastAudioAt = startedAt
    const attach = (next) => {
      adapter = next
      adapter.on('audio', (chunk) => {
        if (direct) return
        lastAudioAt = Date.now()
        if (dropping || shouldDropAudio(clientSocket ? clientSocket.bufferedAmount : 0)) {
          dropped += 1
          return
        }
        if (clientSocket && clientSocket.readyState === 1) clientSocket.send(chunk)
      })
      adapter.on('transcript', (turn) => {
        lastAudioAt = Date.now()
        if (pausedAt !== null) setStandby(false)
        if (!turn?.text || !turn.role) return
        const next = { role: turn.role, text: turn.text, final: turn.final === true }
        if (next.role === 'assistant') {
          spoken.turn(next)
          return
        }
        spoken.callerSpoke()
        callerTurn.turn(next)
      })
      adapter.on('delegate', (event) => {
        const question = callerTurn.text() || event.question
        callerTurn.asked()
        spoken.asked()
        send({ type: 'state', state: 'thinking' })
        adapter.inject({ kind: 'thinking', text: 'One moment.', delegationId: event.id })
        let said = false
        const speak = (text) => adapter.inject({ kind: 'commentary', text, delegationId: event.id })
        void ask(
          question,
          (text) => { if (text !== '' || !said) speak(text) },
          (text) => { said = true; speak(text) },
        )
      })
      adapter.on('tool', (event) => {
        callerTurn.asked()
        spoken.asked()
        send({ type: 'state', state: 'thinking' })
        void ask(event.question, (text) => {
          adapter.inject({ kind: 'tool', id: event.id, name: event.name, text })
        })
      })
      adapter.on('usage', (next) => {
        lastAudioAt = Date.now()
        meter = { ...meter, ...next }
        void reportUsage()
      })
      adapter.on('standby', (paused) => {
        setStandby(paused === true)
        log({ event: 'standby', paused: paused === true, atSeconds: (Date.now() - startedAt) / 1000 })
      })
      adapter.on('interrupted', () => {
        callerTurn.spokeOver()
        spoken.callerSpoke()
        send({ type: 'interrupted' })
      })
      adapter.on('speech', () => {
        callerTurn.spokeOver()
        spoken.callerSpoke()
      })
      // The provider repeats a notice for every dropped chunk; one line per call is enough.
      const noticed = new Set()
      adapter.on('notice', (code) => {
        if (noticed.has(code)) return
        noticed.add(code)
        log({ event: 'provider_notice', code })
      })
      adapter.on('error', (error) => {
        log({ event: 'provider_error', code: error?.code ?? '', detail: error?.detail ?? '' })
        void finish('provider_error')
      })
      adapter.on('closed', () => {
        providerClosed = true
        onProviderClosed?.()
        void finish('provider_error')
      })
    }
    try {
      if (direct) {
        wantOffer = true
        send({ type: 'offer_required' })
        const sdp = await Promise.race([
          offerPromise,
          new Promise((_, reject) => setTimeout(() => reject(new Error('offer_timeout')), 15000)),
        ])
        const exchanged = await exchangeSdp({
          fetchImpl: deps.fetch,
          apiKey: deps.openaiApiKey,
          config,
          sdp,
          liveHttpUrl: deps.liveHttpUrl,
          realtimeHttpUrl: deps.realtimeHttpUrl,
          sidebandUrlFor: deps.sidebandUrlFor,
        })
        send({ type: 'answer', sdp: exchanged.answer })
        const sideband = exchanged.dialect === 'realtime'
          ? createOpenAiRealtimeAdapter({
            apiKey: deps.openaiApiKey,
            url: exchanged.sidebandUrl,
            WebSocketImpl: deps.WebSocketImpl,
            omitAudioFormat: true,
          })
          : createLiveSideband({
            apiKey: deps.openaiApiKey,
            url: exchanged.sidebandUrl,
            WebSocketImpl: deps.WebSocketImpl,
          })
        attach(sideband)
        await sideband.open(config)
      } else {
        const relay = deps.adapterFor(provider, String(config.model ?? ''))
        attach(relay)
        await relay.open(config)
      }
    } catch (error) {
      log({
        event: 'open_failed',
        error: String(error?.message ?? 'unknown').slice(0, 80),
        status: error?.status ?? null,
        code: error?.code ?? null,
        param: error?.param ?? null,
      })
      await finish('provider_error')
      return
    }
    // The person hung up, or the session was closed, while the provider was opening.
    if (ended) return
    muteTail = createMuteTail({
      rate: Number(config.audio?.inRate ?? 24000),
      sendSilence: direct ? null : (frame) => { if (!ended) adapter.sendAudio(frame) },
      mute: () => adapter.mute?.(),
      unmute: () => adapter.unmute?.(),
      tailMs: Number(deps.muteTailMs ?? MUTE_TAIL_MS),
    })
    if ((!clientSocket || clientSocket.readyState !== 1) && !parkedSessions.has(sessionId)) {
      await finish('network_lost')
      return
    }
    send(readyFrame(config))
    log({ event: 'ready' })
    if (tickMs > 0) tickTimer = setInterval(() => { void reportUsage() }, tickMs)
    if (idleMs > 0) {
      idleTimer = setInterval(() => {
        if (Date.now() - lastAudioAt >= idleMs) void finish('idle')
      }, Math.min(idleMs, 5000))
    }
  })()

  const onMessage = (raw, isBinary) => {
    if (!isBinary && Buffer.isBuffer(raw) && looksLikeJson(raw)) {
      let early
      try {
        early = JSON.parse(raw.toString())
      } catch {
        early = null
      }
      if (wantOffer && early?.type === 'offer') {
        wantOffer = false
        offerResolve(String(early.sdp ?? ''))
        return
      }
      if (early?.type === 'ping') {
        if (!ended) pong()
        return
      }
    }
    if (ended || !adapter) return
    if (isBinary || (Buffer.isBuffer(raw) && !looksLikeJson(raw))) {
      if (direct || muted || dropping) return
      lastAudioAt = Date.now()
      adapter.sendAudio(raw)
      return
    }
    let message
    try {
      message = JSON.parse(raw.toString())
    } catch {
      return
    }
    if (message.type === 'mute') {
      muted = true
      muteTail?.mute()
    }
    if (message.type === 'unmute') {
      muted = false
      muteTail?.unmute()
    }
    if (message.type === 'interrupt') adapter.interrupt()
    if (message.type === 'artifact_shown') watchArtifact.shown(message.messageId)
    if (message.type === 'text') typedTurn(message)
    if (message.type === 'end') void finish('user_end')
  }
  socket.on('message', onMessage)

  const onClose = (mine) => {
    if (adopted || ended || clientSocket !== mine) return
    if (!sessionId || disconnectPlan(clientName) !== 'park') {
      if (sessionId) void finish('network_lost')
      return
    }
    clientSocket = null
    clearTimeout(parkTimer)
    parkTimer = setTimeout(() => {
      parkedSessions.delete(sessionId)
      void finish('network_lost')
    }, Number(deps.reconnectGraceMs ?? CARPLAY_RECONNECT_MS))
    parkedSessions.set(sessionId, {
      adopt(next) {
        clearTimeout(parkTimer)
        parkedSessions.delete(sessionId)
        clientSocket = next
        next.on('message', onMessage)
        next.on('error', () => next.terminate?.())
        next.on('close', () => onClose(next))
        watchClient(next)
        send(readyFrame(lastConfig))
      },
    })
  }
  // ws reports a malformed frame as 'error'. Without a listener Node throws
  // and every conversation on this process dies. The close event follows.
  socket.on('error', () => socket.terminate?.())
  socket.on('close', () => onClose(socket))
  watchClient(socket)
}

const NATIVE_ORIGINS = new Set([
  'capacitor://localhost',
  'ionic://localhost',
  'https://localhost',
  'http://localhost',
])

/**
 * Browser tabs send Origin. Native URLSession sockets (CarPlay) send none, and
 * Capacitor WebViews send their local shell origin. Every socket still needs a
 * valid single-use ticket.
 */
export function originAllowed(origin, allowed) {
  if (!allowed || !origin) return true
  if (NATIVE_ORIGINS.has(origin)) return true
  const list = String(allowed).split(',').map((item) => item.trim()).filter(Boolean)
  if (list.length === 0) return true
  return list.includes(origin)
}

const TICKET_MAX_LENGTH = 2048

/** A compact JWT. Anything else is refused before it costs a backend call. */
export function looksLikeTicket(ticket) {
  return typeof ticket === 'string'
    && ticket.length > 0
    && ticket.length <= TICKET_MAX_LENGTH
    && /^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/.test(ticket)
}

function looksLikeJson(raw) {
  const text = raw.toString().trimStart()
  return text.startsWith('{') || text.startsWith('[')
}

function emptyMeter() {
  return {
    seconds: 0,
    audioInTokens: 0,
    audioOutTokens: 0,
    audioCacheTokens: 0,
    textInTokens: 0,
    textOutTokens: 0,
    textItems: 0,
  }
}
