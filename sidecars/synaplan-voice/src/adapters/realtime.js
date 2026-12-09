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

const ANNOUNCE_EVENT_PREFIX = 'announce_'
const TRUNCATE_EVENT_PREFIX = 'truncate_'
const PCM16_BYTES_PER_SAMPLE = 2

/**
 * How the voice says the answer to a message the person typed into the
 * call. The answer is already written by Synaplan, so the voice must not
 * look it up again or shorten it to a remark.
 */
export const TYPED_ANSWER_RULE = 'The user typed a message into the chat and Synaplan answered it. Say this answer to the user now, in the language of the conversation. Keep every fact, add nothing, and do not call a tool:'

/**
 * OpenAI Realtime dialect, shared by GPT-Realtime and xAI Grok Voice.
 * Facts go through consult_synaplan. Token usage is accumulated across
 * responses. xAI does not report tokens; it counts text items instead and
 * leaves the session length to the gateway clock.
 *
 * The provider sends a reply many times faster than it is spoken, so most
 * of it waits in the listener's player. When the caller talks over it the
 * provider has long finished: the adapter then reports `interrupted`, so
 * the player is emptied, and truncates the item to what was heard, so the
 * model does not believe it said the rest.
 */
export function createRealtimeAdapter({
  apiKey,
  url,
  WebSocketImpl = WebSocket,
  countTextItems = false,
  omitAudioFormat = false,
  headers,
  announces = false,
  announceRole = 'system',
  transcriptionModel = 'gpt-4o-mini-transcribe',
  cumulativeFinals = false,
  now = () => Date.now(),
  pingMs,
} = {}) {
  const listeners = new Map()
  let ws = null
  let opened = false
  let textItems = 0
  const seenItems = new Set()
  const turns = createTurnAssembler((turn) => emit(listeners, 'transcript', turn), { autoCommit: false })
  let openInput = null
  let totals = emptyUsage()
  let responding = false
  let hearing = false
  let announced = 0
  let truncated = 0
  let outRate = 24000
  // The reply the listener is hearing: { id, index, ms, startsAt }.
  let playing = null
  let cutItem = null
  const waiting = []

  /** Said only between turns: a response on top of another one is refused. */
  const sayWaiting = () => {
    if (responding || hearing || waiting.length === 0) return
    const text = waiting.shift()
    const id = `${ANNOUNCE_EVENT_PREFIX}${++announced}`
    responding = true
    send({
      type: 'conversation.item.create',
      event_id: `${id}_item`,
      item: { type: 'message', role: announceRole, content: [{ type: 'input_text', text }] },
    })
    send({ type: 'response.create', event_id: id })
  }

  const inputItem = (itemId) => {
    const id = String(itemId ?? 'input')
    if (openInput !== null && openInput !== id) turns.commit('user')
    openInput = id
  }

  const send = (payload) => {
    if (ws && ws.readyState === WebSocketImpl.OPEN) ws.send(JSON.stringify(payload))
  }

  /** Audio is played in the order it arrives, one item after the other. */
  const notePlayback = (event, bytes) => {
    const id = String(event.item_id ?? '')
    const ms = (bytes / PCM16_BYTES_PER_SAMPLE / outRate) * 1000
    if (!playing || playing.id !== id) {
      const at = now()
      const startsAt = playing ? Math.max(at, playing.startsAt + playing.ms) : at
      playing = { id, index: Number(event.content_index ?? 0), ms: 0, startsAt }
    }
    playing.ms += ms
  }

  /** True when the caller talked over audio the listener had not heard yet. */
  const cutPlayback = () => {
    const reply = playing
    if (!reply) return false
    const heard = now() - reply.startsAt
    if (heard >= reply.ms) return false
    playing = null
    cutItem = reply.id
    if (reply.id !== '') {
      send({
        type: 'conversation.item.truncate',
        event_id: `${TRUNCATE_EVENT_PREFIX}${++truncated}`,
        item_id: reply.id,
        content_index: reply.index,
        audio_end_ms: Math.max(0, Math.floor(Math.min(heard, reply.ms))),
      })
    }
    return true
  }

  const noteTextItem = (item) => {
    if (!countTextItems || !item || item.type !== 'message') return
    const id = String(item.id ?? '')
    if (id !== '' && seenItems.has(id)) return
    if (id !== '') seenItems.add(id)
    textItems += 1
    emit(listeners, 'usage', { textItems })
  }

  const addUsage = (usage) => {
    if (countTextItems || !usage) return
    const next = mapRealtimeUsage(usage)
    totals = {
      audioInTokens: totals.audioInTokens + next.audioInTokens,
      audioOutTokens: totals.audioOutTokens + next.audioOutTokens,
      audioCacheTokens: totals.audioCacheTokens + next.audioCacheTokens,
      textInTokens: totals.textInTokens + next.textInTokens,
      textOutTokens: totals.textOutTokens + next.textOutTokens,
    }
    emit(listeners, 'usage', { ...totals })
  }

  return {
    on: (event, fn) => listen(listeners, event, fn),
    async open(config) {
      const socketUrl = typeof url === 'function'
        ? url(config)
        : (url ?? `wss://api.openai.com/v1/realtime?model=${encodeURIComponent(config.model ?? '')}`)
      outRate = Number(config.audio?.outRate) > 0 ? Number(config.audio.outRate) : 24000
      await new Promise((resolve, reject) => {
        ws = new WebSocketImpl(socketUrl, {
          headers: headers ?? { Authorization: `Bearer ${apiKey ?? ''}` },
        })
        ws.on('error', (error) => {
          if (!opened) reject(error)
          else emit(listeners, 'error', error)
        })
        watchProvider(ws, (error) => emit(listeners, 'error', error), pingMs)
        ws.on('open', () => send(sessionUpdate(config, { omitAudioFormat, transcriptionModel })))
        ws.on('message', (raw) => {
          let event
          try {
            event = JSON.parse(raw.toString())
          } catch {
            return
          }
          if (event.type === 'session.updated') {
            if (!opened) {
              opened = true
              resolve()
            }
          }
          const audio = event.delta && (event.type === 'response.output_audio.delta' || event.type === 'response.audio.delta')
          // What is left of a reply that was talked over is not played.
          if (audio && (cutItem === null || String(event.item_id ?? '') !== cutItem)) {
            const chunk = Buffer.from(event.delta, 'base64')
            notePlayback(event, chunk.length)
            emit(listeners, 'audio', chunk)
          }
          if (event.type === 'input_audio_buffer.speech_started') emit(listeners, cutPlayback() ? 'interrupted' : 'speech')
          if (event.type === 'conversation.item.input_audio_transcription.delta') {
            inputItem(event.item_id)
            turns.append('user', String(event.delta ?? ''))
          }
          if (event.type === 'conversation.item.input_audio_transcription.updated') {
            inputItem(event.item_id)
            turns.replace('user', String(event.transcript ?? ''))
          }
          if (event.type === 'conversation.item.input_audio_transcription.completed') {
            inputItem(event.item_id)
            // xAI repeats this event with the growing sentence for one item.
            // The turn ends when the reply to it starts.
            if (cumulativeFinals) {
              turns.replace('user', String(event.transcript ?? ''))
            } else {
              turns.commit('user', String(event.transcript ?? ''))
              openInput = null
            }
          }
          if (event.type === 'conversation.item.done' || event.type === 'conversation.item.added' || event.type === 'conversation.item.created') {
            const item = event.item ?? {}
            noteTextItem(item)
            if (event.type === 'conversation.item.done' && openInput !== null && String(item.id ?? event.item_id ?? '') === openInput) {
              turns.commit('user')
              openInput = null
            }
          }
          if (event.type === 'response.output_audio_transcript.delta' || event.type === 'response.audio_transcript.delta') {
            turns.append('assistant', String(event.delta ?? ''))
          }
          if (event.type === 'response.output_audio_transcript.done' || event.type === 'response.audio_transcript.done') {
            turns.commit('assistant', String(event.transcript ?? ''))
          }
          if (event.type === 'response.function_call_arguments.done' && event.name === 'consult_synaplan') {
            emit(listeners, 'tool', {
              id: String(event.call_id ?? ''),
              name: 'consult_synaplan',
              question: questionFrom(event.arguments),
            })
          }
          if (event.type === 'input_audio_buffer.speech_started') hearing = true
          if (event.type === 'input_audio_buffer.speech_stopped') hearing = false
          if (event.type === 'response.created') {
            responding = true
            if (cumulativeFinals) {
              turns.commit('user')
              openInput = null
            }
          }
          if (event.type === 'response.done') {
            addUsage(event.response?.usage)
            responding = false
            sayWaiting()
          }
          if (event.type === 'error') {
            // A refused announcement is not worth the call: only that sentence is lost.
            if (String(event.error?.event_id ?? '').startsWith(ANNOUNCE_EVENT_PREFIX)) {
              responding = false
              return
            }
            // The provider had less audio than the clock said: nothing to cut.
            if (isRefusedTruncate(event.error)) return
            if (isDroppedAudio(event.error)) {
              emit(listeners, 'notice', String(event.error.code))
              return
            }
            emit(listeners, 'error', new Error('provider_error'))
          }
        })
        ws.on('close', () => {
          if (!opened) {
            reject(new Error('provider_closed'))
            return
          }
          turns.commitAll()
          emit(listeners, 'closed')
        })
      })
    },
    sendAudio(chunk) {
      send({ type: 'input_audio_buffer.append', audio: Buffer.from(chunk).toString('base64') })
    },
    interrupt() {
      send({ type: 'response.cancel' })
    },
    inject(payload) {
      if (payload.kind !== 'tool') return
      send({
        type: 'conversation.item.create',
        item: {
          type: 'function_call_output',
          call_id: payload.id,
          output: String(payload.text ?? ''),
        },
      })
      send({ type: 'response.create' })
    },
    ...(announces
      ? {
        announce(text) {
          waiting.push(`Tell the user this now, in one short sentence, in the language of the conversation: ${String(text ?? '')}`)
          sayWaiting()
        },
        speak(text) {
          waiting.push(`${TYPED_ANSWER_RULE}\n\n${String(text ?? '')}`)
          sayWaiting()
        },
      }
      : {}),
    close() {
      ws?.close()
    },
  }
}

/** OpenAI's own Realtime takes a system item between turns and says it. */
export function createOpenAiRealtimeAdapter(options = {}) {
  return createRealtimeAdapter({ ...options, announces: true })
}

/** OpenAI answers a truncate past the audio with an error that names no event. */
function isRefusedTruncate(error) {
  if (String(error?.event_id ?? '').startsWith(TRUNCATE_EVENT_PREFIX)) return true
  return error?.code === 'invalid_value' && /audio content of \d+ms is already shorter/i.test(String(error?.message ?? ''))
}

export function mapRealtimeUsage(usage = {}) {
  const input = usage.input_token_details ?? {}
  const output = usage.output_token_details ?? {}
  const cached = input.cached_tokens_details ?? {}
  const audioCache = Number(cached.audio_tokens ?? 0)
  const audioIn = Number(input.audio_tokens ?? 0)
  return {
    audioInTokens: Math.max(0, audioIn - audioCache),
    audioOutTokens: Number(output.audio_tokens ?? 0),
    audioCacheTokens: audioCache,
    textInTokens: Number(input.text_tokens ?? 0),
    textOutTokens: Number(output.text_tokens ?? 0),
  }
}

export function realtimeSessionPayload(config, options = {}) {
  const omitAudioFormat = options.omitAudioFormat === true
  const output = {}
  if (!omitAudioFormat) output.format = { type: 'audio/pcm', rate: config.audio?.outRate ?? 24000 }
  if (config.voice) output.voice = config.voice
  const input = {
    transcription: { model: options.transcriptionModel ?? 'gpt-4o-mini-transcribe' },
    turn_detection: { type: 'server_vad' },
  }
  if (!omitAudioFormat) input.format = { type: 'audio/pcm', rate: config.audio?.inRate ?? 24000 }
  return {
    type: 'realtime',
    model: config.model,
    instructions: config.instructions,
    tools: [{
      type: 'function',
      name: 'consult_synaplan',
      description: 'Ask Synaplan for the answer. Required for every factual question and every request to create an image, video, audio or document. Pass the whole request. The answer takes a few seconds: first say one short sentence, in the language the person speaks, that you are looking it up, then call this.',
      parameters: {
        type: 'object',
        properties: { question: { type: 'string' } },
        required: ['question'],
      },
    }],
    tool_choice: 'auto',
    audio: { input, output },
  }
}

function sessionUpdate(config, options) {
  return { type: 'session.update', session: realtimeSessionPayload(config, options) }
}

function questionFrom(raw) {
  try {
    const parsed = JSON.parse(String(raw ?? ''))
    return String(parsed.question ?? '')
  } catch {
    return ''
  }
}

function emptyUsage() {
  return {
    audioInTokens: 0,
    audioOutTokens: 0,
    audioCacheTokens: 0,
    textInTokens: 0,
    textOutTokens: 0,
  }
}
