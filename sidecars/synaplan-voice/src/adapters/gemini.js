import WebSocket from 'ws'
import { watchProvider } from '../liveness.js'
import { createTurnAssembler } from '../turns.js'
import { TYPED_ANSWER_RULE } from './realtime.js'

export const CONNECT_TIMEOUT_MS = 20_000

/** About two seconds of 20 ms microphone frames, kept while a GoAway moves the socket. */
export const PENDING_AUDIO_FRAMES = 100

function listen(map, event, fn) {
  const list = map.get(event) ?? []
  list.push(fn)
  map.set(event, list)
}

function emit(map, event, payload) {
  for (const fn of map.get(event) ?? []) fn(payload)
}

/** The extended thinking model refuses a setup without a thinking level. */
export const THINKING_LEVEL = 'LOW'

const thinks = (model) => String(model ?? '').includes('extended-thinking')

/**
 * Gemini Live. Facts go through consult_synaplan. A GoAway reconnects with
 * the resumption handle instead of starting a second billed conversation.
 *
 * A sentence the voice has to say is sent as a user turn. That turn stops
 * whatever the model is saying, so it waits until the model is idle.
 */
export function createGeminiAdapter({
  apiKey,
  url,
  WebSocketImpl = WebSocket,
} = {}) {
  const socketUrl = url ?? `wss://generativelanguage.googleapis.com/ws/google.ai.generativelanguage.v1beta.GenerativeService.BidiGenerateContent?key=${apiKey ?? ''}`
  const listeners = new Map()
  const turns = createTurnAssembler((turn) => emit(listeners, 'transcript', turn))
  let ws = null
  let config = null
  let handle = ''
  let opened = false
  let closing = false
  let pending = []
  let generating = false
  const openCalls = new Set()
  const cancelledCalls = new Set()
  const waiting = []

  const sayWaiting = () => {
    if (!live || generating || openCalls.size > 0 || waiting.length === 0) return
    generating = true
    send({
      clientContent: {
        turns: [{ role: 'user', parts: [{ text: waiting.shift() }] }],
        turnComplete: true,
      },
    })
  }

  const send = (payload) => {
    if (ws && ws.readyState === WebSocketImpl.OPEN) ws.send(JSON.stringify(payload))
  }

  // True once the current socket has answered the setup.
  let live = false

  // What the caller says while the socket moves is sent once the new one
  // is set up, oldest first. Past the limit the oldest frame goes.
  const flushPending = () => {
    const queued = pending
    pending = []
    for (const payload of queued) send(payload)
  }

  const setup = () => {
    const generationConfig = { responseModalities: ['AUDIO'] }
    if (thinks(config.model)) generationConfig.thinkingConfig = { thinkingLevel: THINKING_LEVEL }
    const voice = String(config.voice ?? '').trim()
    if (voice !== '') {
      generationConfig.speechConfig = {
        voiceConfig: { prebuiltVoiceConfig: { voiceName: voice } },
      }
    }
    const body = {
      model: `models/${config.model}`,
      generationConfig,
      systemInstruction: { parts: [{ text: config.instructions }] },
      tools: [{
        functionDeclarations: [{
          name: 'consult_synaplan',
          description: 'Ask Synaplan for the answer. Required for every factual question and every request to create an image, video, audio or document. Pass the whole request. The answer takes a few seconds: first say one short sentence, in the language the person speaks, that you are looking it up, then call this.',
          parameters: {
            type: 'OBJECT',
            properties: { question: { type: 'STRING' } },
            required: ['question'],
          },
        }],
      }],
      inputAudioTranscription: {},
      outputAudioTranscription: {},
      realtimeInputConfig: {
        automaticActivityDetection: { endOfSpeechSensitivity: 'END_SENSITIVITY_HIGH' },
      },
      contextWindowCompression: { slidingWindow: {} },
      sessionResumption: handle ? { handle } : {},
    }
    send({ setup: body })
  }

  /**
   * One provider socket. `connect` settles once: with the setup answer, or
   * with the reason the socket did not get that far. A socket that a GoAway
   * replaced is stale and no longer speaks for the call.
   */
  const connect = () => new Promise((resolve, reject) => {
    const socket = new WebSocketImpl(socketUrl)
    ws = socket
    live = false
    let settled = false
    const settle = (error) => {
      if (settled) return false
      settled = true
      clearTimeout(timer)
      if (error) reject(error)
      else resolve()
      return true
    }
    const timer = setTimeout(() => {
      if (settle(new Error('provider_timeout'))) socket.close()
    }, CONNECT_TIMEOUT_MS)
    watchProvider(socket, (error) => {
      if (socket === ws && !closing) emit(listeners, 'error', error)
    })
    socket.on('error', (error) => {
      if (settle(error) || socket !== ws || closing) return
      emit(listeners, 'error', error)
    })
    socket.on('open', () => setup())
    socket.on('message', (raw) => {
      if (socket !== ws) return
      let event
      try {
        event = JSON.parse(raw.toString())
      } catch {
        return
      }
      if (event.sessionResumptionUpdate?.newHandle) handle = String(event.sessionResumptionUpdate.newHandle)
      if (event.goAway && !closing) {
        // The socket that asked for the move is replaced before it closes,
        // so its close is not taken for the end of the call.
        settle()
        connect().catch((error) => {
          if (!closing) emit(listeners, 'error', error)
        })
        socket.close()
        return
      }
      if (event.setupComplete) {
        opened = true
        live = true
        settle()
        flushPending()
        sayWaiting()
      }
      const input = event.serverContent?.inputTranscription
      if (input?.text) turns.append('user', String(input.text))
      if (input?.finished) turns.commit('user')
      const output = event.serverContent?.outputTranscription
      if (output?.text) turns.append('assistant', String(output.text))
      if (output?.finished) turns.commit('assistant')
      for (const part of event.serverContent?.modelTurn?.parts ?? []) {
        generating = true
        if (part.inlineData?.data) emit(listeners, 'audio', Buffer.from(part.inlineData.data, 'base64'))
      }
      // The model gave up on these calls: their answers are no longer wanted.
      for (const id of event.toolCallCancellation?.ids ?? []) {
        if (openCalls.delete(String(id))) cancelledCalls.add(String(id))
      }
      for (const call of event.toolCall?.functionCalls ?? []) {
        openCalls.add(String(call.id))
        const args = call.args ?? {}
        emit(listeners, 'tool', {
          id: call.id,
          name: call.name,
          question: String(args.question ?? ''),
        })
      }
      if (event.usageMetadata) emit(listeners, 'usage', mapGeminiUsage(event.usageMetadata))
      if (event.serverContent?.interrupted) {
        emit(listeners, 'interrupted')
        turns.commit('assistant')
        generating = false
      }
      if (event.serverContent?.turnComplete) {
        turns.commit('assistant')
        generating = false
      }
      sayWaiting()
    })
    socket.on('close', () => {
      // Closed before the setup answer: the open, or the reconnect, failed.
      if (settle(new Error('provider_closed'))) return
      if (socket !== ws || closing) return
      // The provider hung up mid-call. Without this the call keeps
      // "listening" while every word is dropped.
      turns.commitAll()
      emit(listeners, 'closed')
    })
  })

  return {
    on: (event, fn) => listen(listeners, event, fn),
    open: async (next) => {
      config = next
      await connect()
    },
    sendAudio(chunk) {
      const payload = {
        realtimeInput: {
          audio: { mimeType: 'audio/pcm;rate=16000', data: Buffer.from(chunk).toString('base64') },
        },
      }
      if (live) {
        send(payload)
        return
      }
      if (!opened || closing) return
      pending.push(payload)
      if (pending.length > PENDING_AUDIO_FRAMES) pending.shift()
    },
    interrupt() {},
    inject(payload) {
      if (payload.kind !== 'tool') return
      const id = String(payload.id)
      openCalls.delete(id)
      if (cancelledCalls.delete(id)) {
        sayWaiting()
        return
      }
      // The extended thinking model does not take a schedule for the answer.
      const response = thinks(config?.model)
        ? { result: payload.text }
        : { result: payload.text, scheduling: 'WHEN_IDLE' }
      generating = true
      send({ toolResponse: { functionResponses: [{ id: payload.id, name: payload.name, response }] } })
    },
    announce(text) {
      waiting.push(`Tell the user this now, in one short sentence, in the language of the conversation: ${String(text ?? '')}`)
      sayWaiting()
    },
    speak(text) {
      waiting.push(`${TYPED_ANSWER_RULE}\n\n${String(text ?? '')}`)
      sayWaiting()
    },
    close() {
      closing = true
      pending = []
      ws?.close()
      turns.commitAll()
      emit(listeners, 'closed')
    },
    resumptionHandle: () => handle,
  }
}

export function mapGeminiUsage(usage = {}) {
  const audioIn = tokensFor(usage.promptTokensDetails, 'AUDIO')
  const audioOut = tokensFor(usage.responseTokensDetails ?? usage.candidatesTokensDetails, 'AUDIO')
  return {
    seconds: Number(usage.seconds ?? 0),
    audioInTokens: audioIn,
    audioOutTokens: audioOut,
    audioCacheTokens: tokensFor(usage.cacheTokensDetails, 'AUDIO'),
    textInTokens: Math.max(0, Number(usage.promptTokenCount ?? 0) - audioIn),
    // Thinking is billed at the output price and is not part of the response count.
    textOutTokens: Math.max(0, Number(usage.responseTokenCount ?? usage.candidatesTokenCount ?? 0) - audioOut)
      + Number(usage.thoughtsTokenCount ?? 0),
  }
}

function tokensFor(details, modality) {
  if (!Array.isArray(details)) return 0
  return details
    .filter((row) => row && row.modality === modality)
    .reduce((sum, row) => sum + Number(row.tokenCount ?? 0), 0)
}
