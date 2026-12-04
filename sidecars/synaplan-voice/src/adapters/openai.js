import WebSocket from 'ws'
import { watchProvider } from '../liveness.js'
import { createTurnAssembler } from '../turns.js'
import { isDroppedAudio } from './providerNotice.js'

function listen(map, event, fn) {
  const list = map.get(event) ?? []
  list.push(fn)
  map.set(event, list)
}

function emit(map, event, payload) {
  for (const fn of map.get(event) ?? []) fn(payload)
}

/**
 * OpenAI GPT-Live. Client delegation: the model asks, Synaplan answers,
 * and the spoken reply is commentary. store stays false.
 */
export function createOpenAiAdapter({
  apiKey,
  region = 'us',
  url,
  WebSocketImpl = WebSocket,
  pingMs,
} = {}) {
  const host = region === 'eu' ? 'eu.api.openai.com' : 'api.openai.com'
  const socketUrl = url ?? `wss://${host}/v1/live/sessions`
  const listeners = new Map()
  const state = {}
  let ws = null
  let lastInjectAt = 0
  let announced = 0
  let opened = false

  const send = (payload) => {
    if (ws && ws.readyState === WebSocketImpl.OPEN) ws.send(JSON.stringify(payload))
  }

  return {
    on: (event, fn) => listen(listeners, event, fn),
    async open(config) {
      await new Promise((resolve, reject) => {
        ws = new WebSocketImpl(socketUrl, {
          headers: { Authorization: `Bearer ${apiKey ?? ''}` },
        })
        ws.on('error', (error) => {
          if (!opened) reject(error)
          else emit(listeners, 'error', error)
        })
        watchProvider(ws, (error) => emit(listeners, 'error', error), pingMs)
        ws.on('open', () => {
          send({
            type: 'session.start',
            session: {
              model: config.model,
              store: false,
              instructions: config.instructions,
              audio: {
                format: { type: 'audio/pcm', rate: config.audio?.inRate ?? 24000 },
                output: { voice: config.voice || 'marin' },
              },
              delegation: { type: 'client' },
            },
          })
        })
        ws.on('message', (raw) => {
          let event
          try {
            event = JSON.parse(raw.toString())
          } catch {
            return
          }
          if (event.type === 'session.started') {
            opened = true
            resolve()
          }
          applyLiveServerEvent(event, state, (name, payload) => emit(listeners, name, payload))
        })
        ws.on('close', () => {
          if (!opened) {
            reject(new Error('provider_closed'))
            return
          }
          state.turns?.commitAll()
          emit(listeners, 'closed')
        })
      })
    },
    sendAudio(chunk) {
      send({ type: 'session.input_audio.append', audio: Buffer.from(chunk).toString('base64') })
    },
    interrupt() {
      send({ type: 'session.interrupt' })
    },
    inject(payload) {
      lastInjectAt = Date.now()
      if (payload.kind === 'thinking') {
        send({ type: 'session.thinking.append', delegation_id: payload.delegationId, content: payload.text })
        return
      }
      for (const content of commentaryChunks(payload.text)) {
        send({ type: 'session.commentary.append', delegation_id: payload.delegationId, content })
      }
    },
    announce(text) {
      lastInjectAt = Date.now()
      send(liveAnnouncement(text, ++announced))
    },
    speak(text) {
      lastInjectAt = Date.now()
      for (const frame of liveAnswer(text, () => ++announced)) send(frame)
    },
    async close() {
      const wait = Date.now() - lastInjectAt < 500 ? 500 - (Date.now() - lastInjectAt) : 0
      if (wait > 0) await new Promise((resolve) => setTimeout(resolve, wait))
      send({ type: 'session.close' })
      ws?.close()
    },
  }
}

/**
 * Sideband for a Live WebRTC call. The browser already carries the audio.
 * This socket only hears usage, delegation and transcripts.
 */
export function createLiveSideband({ apiKey, url, WebSocketImpl = WebSocket, pingMs } = {}) {
  const listeners = new Map()
  const state = {}
  let ws = null
  let opened = false
  let lastInjectAt = 0
  let announced = 0

  const send = (payload) => {
    if (ws && ws.readyState === WebSocketImpl.OPEN) ws.send(JSON.stringify(payload))
  }

  return {
    on: (event, fn) => listen(listeners, event, fn),
    async open() {
      await new Promise((resolve, reject) => {
        ws = new WebSocketImpl(url, {
          headers: { Authorization: `Bearer ${apiKey ?? ''}` },
        })
        ws.on('error', (error) => {
          if (!opened) reject(error)
          else emit(listeners, 'error', error)
        })
        watchProvider(ws, (error) => emit(listeners, 'error', error), pingMs)
        ws.on('open', () => {
          opened = true
          resolve()
        })
        ws.on('message', (raw) => {
          let event
          try {
            event = JSON.parse(raw.toString())
          } catch {
            return
          }
          applyLiveServerEvent(event, state, (name, payload) => emit(listeners, name, payload))
        })
        ws.on('close', () => {
          if (!opened) {
            reject(new Error('provider_closed'))
            return
          }
          state.turns?.commitAll()
          emit(listeners, 'closed')
        })
      })
    },
    sendAudio() {},
    interrupt() {
      send({ type: 'session.interrupt' })
    },
    mute() {
      send({ type: 'session.input_audio.mute' })
    },
    unmute() {
      send({ type: 'session.input_audio.unmute' })
    },
    inject(payload) {
      lastInjectAt = Date.now()
      if (payload.kind === 'thinking') {
        send({ type: 'session.thinking.append', delegation_id: payload.delegationId, content: payload.text })
        return
      }
      for (const content of commentaryChunks(payload.text)) {
        send({ type: 'session.commentary.append', delegation_id: payload.delegationId, content })
      }
    },
    announce(text) {
      lastInjectAt = Date.now()
      send(liveAnnouncement(text, ++announced))
    },
    speak(text) {
      lastInjectAt = Date.now()
      for (const frame of liveAnswer(text, () => ++announced)) send(frame)
    },
    async close() {
      const wait = Date.now() - lastInjectAt < 500 ? 500 - (Date.now() - lastInjectAt) : 0
      if (wait > 0) await new Promise((resolve) => setTimeout(resolve, wait))
      send({ type: 'session.close' })
      ws?.close()
    },
  }
}

/**
 * GPT-Live sends transcript deltas for both speakers on one full-duplex
 * stream and no turn-complete event, so the turn assembler decides where a
 * turn ends. state.now can pin the clock in tests.
 */
export function applyLiveServerEvent(event, state, emit) {
  state.emitTranscript = (turn) => emit('transcript', turn)
  state.turns ??= createTurnAssembler((turn) => state.emitTranscript(turn), state.now ? { now: state.now } : {})
  const turns = state.turns

  if (event.type === 'session.input_transcript.delta') turns.append('user', event.delta)
  if (event.type === 'session.input_transcript.done') turns.commit('user', event.transcript)
  if (event.type === 'session.output_audio.delta' && event.delta) {
    emit('audio', Buffer.from(event.delta, 'base64'))
  }
  if (event.type === 'session.output_transcript.delta') turns.append('assistant', event.delta ?? event.transcript)
  if (event.type === 'session.output_transcript.done') turns.commit('assistant', event.transcript)
  if (event.type === 'session.delegation.created' && event.delegation?.target === 'client') {
    emit('delegate', { id: event.delegation.id, question: turns.text('user') || String(event.delegation.task ?? '') })
  }
  if (event.type === 'session.usage.updated') emit('usage', mapOpenAiUsage(event.usage))
  if (event.type === 'session.paused') emit('standby', true)
  if (event.type === 'session.resumed') emit('standby', false)
  if (event.type === 'session.interrupted') {
    emit('interrupted')
    turns.commit('assistant')
  }
  // A refused announcement is not worth the call: only that sentence is lost.
  if (event.type === 'error' && isAnnouncementError(event)) return
  if (event.type === 'error' && isDroppedAudio(event.error)) {
    emit('notice', String(event.error.code))
    return
  }
  if (event.type === 'error') emit('error', providerError(event.error))
  if (event.type === 'session.closed') {
    turns.commitAll()
    if (event.usage) emit('usage', mapOpenAiUsage(event.usage))
    emit('closed')
  }
}

export const ANNOUNCE_EVENT_PREFIX = 'announce_'

/**
 * Something Synaplan has to say on its own, with no question open: general
 * session context, which GPT-Live takes as commentary without a delegation.
 */
export function liveAnnouncement(text, number) {
  return {
    type: 'session.commentary.append',
    event_id: `${ANNOUNCE_EVENT_PREFIX}${number}`,
    delegation_id: null,
    content: commentaryChunks(text)[0],
  }
}

/**
 * Synaplan's answer to a message the person typed into the call. Nobody
 * asked through the voice, so there is no delegation to answer on: the
 * whole answer goes out as commentary of its own, in pieces of the size
 * GPT-Live takes.
 */
export function liveAnswer(text, nextNumber) {
  return commentaryChunks(text)
    .filter((content) => content !== '')
    .map((content) => ({
      type: 'session.commentary.append',
      event_id: `${ANNOUNCE_EVENT_PREFIX}${nextNumber()}`,
      delegation_id: null,
      content,
    }))
}

function isAnnouncementError(event) {
  const id = String(event.error?.client_event_id ?? event.client_event_id ?? '')
  return id.startsWith(ANNOUNCE_EVENT_PREFIX)
}

/**
 * OpenAI takes at most 500 tokens per commentary event and closes the
 * session on a longer one. A full Synaplan answer goes out in pieces on the
 * same delegation. Markdown, link targets and citation marks are not spoken.
 */
export const COMMENTARY_CHUNK_BYTES = 400

export function commentaryChunks(text, maxBytes = COMMENTARY_CHUNK_BYTES) {
  const spoken = String(text ?? '')
    .replace(/!?\[([^\]]*)\]\([^)\s]+\)/g, '$1')
    .replace(/\s*\[\d+(?:\s*,\s*\d+)*\](?:\s*,\s*\[\d+(?:\s*,\s*\d+)*\])*/g, '')
    .replace(/^#{1,6}\s+/gm, '')
    .replace(/^\s*[*-]\s+/gm, '')
    .replace(/[*_`]+/g, '')
    .replace(/[ \t]+/g, ' ')
    .replace(/ +([.,;:!?])/g, '$1')
    .trim()
  if (spoken === '') return ['']

  const chunks = []
  let current = ''
  const append = (part) => {
    const candidate = current === '' ? part : `${current} ${part}`
    if (Buffer.byteLength(candidate, 'utf8') > maxBytes) {
      chunks.push(current)
      current = part
    } else {
      current = candidate
    }
  }

  for (const piece of spoken.split(/(?<=[.!?:;\n])\s+/)) {
    let part = ''
    for (const character of piece) {
      if (Buffer.byteLength(part + character, 'utf8') > maxBytes) {
        append(part)
        part = ''
      }
      part += character
    }
    if (part !== '') {
      append(part)
    }
  }
  if (current !== '') chunks.push(current)

  return chunks
}

function providerError(detail = {}) {
  const error = new Error('provider_error')
  error.code = String(detail?.code ?? detail?.type ?? '')
  error.detail = String(detail?.message ?? '').slice(0, 300)
  return error
}

export function mapOpenAiUsage(usage = {}) {
  return {
    seconds: Number(usage.seconds ?? 0),
    audioInTokens: Number(usage.audio_input_tokens ?? 0),
    audioOutTokens: Number(usage.audio_output_tokens ?? 0),
    audioCacheTokens: Number(usage.audio_cached_tokens ?? 0),
    textInTokens: Number(usage.input_tokens ?? usage.text_input_tokens ?? 0),
    textOutTokens: Number(usage.output_tokens ?? usage.text_output_tokens ?? 0),
  }
}
