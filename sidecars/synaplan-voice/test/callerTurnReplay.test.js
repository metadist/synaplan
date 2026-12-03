import assert from 'node:assert/strict'
import http from 'node:http'
import { test } from 'node:test'
import WebSocket, { WebSocketServer } from 'ws'
import { createGeminiAdapter } from '../src/adapters/gemini.js'
import { createOpenAiRealtimeAdapter } from '../src/adapters/realtime.js'
import { createServer } from '../src/server.js'

const TICKET = 'eyJhbGciOiJIUzI1NiJ9.eyJzaWQiOjd9.c2lnbmF0dXJl'

function listen(server) {
  return new Promise((resolve) => {
    if (server.address?.()) resolve()
    else if (server.listen && !(server instanceof WebSocketServer)) server.listen(0, '127.0.0.1', resolve)
    else server.once('listening', resolve)
  })
}

async function waitFor(predicate) {
  for (let i = 0; i < 400; i += 1) {
    if (predicate()) return
    await new Promise((resolve) => setTimeout(resolve, 10))
  }
  throw new Error('timed out')
}

/** A call through the real gateway and a real adapter against a scripted provider. */
async function call(provider, model, makeAdapter, onProviderOpen) {
  const stored = []
  let nextId = 100
  const backend = http.createServer((req, res) => {
    let body = ''
    req.on('data', (chunk) => { body += chunk })
    req.on('end', () => {
      const url = String(req.url)
      res.writeHead(200, { 'content-type': 'application/json' })
      if (url === '/internal/voice/tickets/redeem') {
        res.end(JSON.stringify({
          sessionId: 31, provider, model, voice: 'a', instructions: 'Ask Synaplan.',
          allowedSeconds: 80, transport: 'relay', audio: { format: 'pcm16', inRate: 24000, outRate: 24000 },
        }))
        return
      }
      if (url.endsWith('/transcript')) {
        const turn = JSON.parse(body).turns[0]
        stored.push([turn.role, turn.text])
        nextId += 1
        res.end(JSON.stringify({ ok: true, messageId: nextId }))
        return
      }
      if (url.endsWith('/delegate')) {
        stored.push(['asked', JSON.parse(body).question])
        res.end(JSON.stringify({ text: 'The document is there.' }))
        return
      }
      res.end(JSON.stringify({ action: 'continue', allowedSeconds: 80, reason: '' }))
    })
  })
  await listen(backend)

  const providerServer = new WebSocketServer({ port: 0, host: '127.0.0.1' })
  await listen(providerServer)
  let providerSocket = null
  providerServer.on('connection', (ws) => {
    providerSocket = ws
    ws.once('message', () => onProviderOpen(ws))
  })

  const gateway = createServer({
    synaplanUrl: `http://127.0.0.1:${backend.address().port}`,
    secret: 'test-secret',
    tickSeconds: 0,
    idleSeconds: 0,
    adapterFor: () => makeAdapter(`ws://127.0.0.1:${providerServer.address().port}`),
  })
  await listen(gateway)

  const client = new WebSocket(`ws://127.0.0.1:${gateway.address().port}/voice/ws?ticket=${TICKET}`)
  const frames = []
  client.on('message', (data, isBinary) => {
    if (!isBinary) frames.push(JSON.parse(data.toString()))
  })
  await waitFor(() => frames.some((frame) => frame.type === 'ready'))

  /** The bubbles the browser would show: a final frame closes a bubble. */
  const bubbles = () => {
    const done = []
    const open = {}
    for (const frame of frames) {
      if (frame.type !== 'transcript') continue
      if (frame.final) {
        done.push([frame.role, frame.text])
        delete open[frame.role]
      } else {
        open[frame.role] = frame.text
      }
    }
    return { done, open }
  }

  return {
    stored,
    frames,
    bubbles,
    say: (event) => providerSocket.send(JSON.stringify(event)),
    async close() {
      client.close()
      await new Promise((resolve) => setTimeout(resolve, 50))
      gateway.close()
      providerServer.close()
      backend.close()
    },
  }
}

const EXPECTED = [
  ['user', 'Ich habe ein Dokument namens Änderungsauftrag, kannst du nachschauen?'],
  ['asked', 'Is the document there?'],
  ['assistant', 'Okay, ich schau kurz nach. Ja, das Dokument ist da'],
  ['user', 'Okay, stopp, stopp, stopp'],
  ['assistant', 'Alles klar.'],
]

test('Gemini: a paused sentence and a barge-in each stay one message', async () => {
  const run = await call(
    'google',
    'gemini-live',
    (url) => createGeminiAdapter({ apiKey: 'k', url }),
    (ws) => ws.send(JSON.stringify({ setupComplete: {} })),
  )
  const content = (serverContent) => run.say({ serverContent })

  content({ inputTranscription: { text: 'Ich habe ein Dokument namens Änderungsauftrag' } })
  content({ inputTranscription: { finished: true } })
  content({ inputTranscription: { text: ', kannst du nachschauen?' } })
  content({ inputTranscription: { finished: true } })
  await waitFor(() => run.bubbles().open.user?.endsWith('nachschauen?'))
  assert.deepEqual(run.stored, [])
  assert.deepEqual(run.bubbles().done, [])

  run.say({ toolCall: { functionCalls: [{ id: 'c1', name: 'consult_synaplan', args: { question: 'Is the document there?' } }] } })
  await waitFor(() => run.stored.length >= 2)

  content({ outputTranscription: { text: 'Okay, ich schau kurz nach. Ja, das Dokument ist da' } })
  content({ inputTranscription: { text: 'Okay, stopp' } })
  content({ interrupted: true })
  content({ inputTranscription: { finished: true } })
  content({ inputTranscription: { text: ', stopp, stopp' } })
  content({ inputTranscription: { finished: true } })
  await waitFor(() => run.bubbles().open.user === 'Okay, stopp, stopp, stopp')
  assert.equal(run.stored.some(([role, text]) => role === 'user' && text.includes('stopp')), false)

  content({ outputTranscription: { text: 'Alles klar.' } })
  content({ turnComplete: true })
  await waitFor(() => run.stored.length >= 5)

  assert.deepEqual(run.stored, EXPECTED)
  assert.deepEqual(run.bubbles().done, EXPECTED.filter(([role]) => role !== 'asked'))
  assert.deepEqual(run.bubbles().open, {})
  await run.close()
})

test('OpenAI Realtime: a paused sentence and a barge-in each stay one message', async () => {
  const run = await call(
    'openai',
    'gpt-realtime',
    (url) => createOpenAiRealtimeAdapter({ apiKey: 'k', url }),
    (ws) => ws.send(JSON.stringify({ type: 'session.updated' })),
  )
  const heard = (id, transcript) => run.say({ type: 'conversation.item.input_audio_transcription.completed', item_id: id, transcript })

  heard('i1', 'Ich habe ein Dokument namens Änderungsauftrag')
  heard('i2', ', kannst du nachschauen?')
  await waitFor(() => run.bubbles().open.user?.endsWith('nachschauen?'))
  assert.deepEqual(run.stored, [])

  run.say({ type: 'response.function_call_arguments.done', name: 'consult_synaplan', call_id: 'c1', arguments: JSON.stringify({ question: 'Is the document there?' }) })
  await waitFor(() => run.stored.length >= 2)

  run.say({ type: 'response.output_audio_transcript.delta', delta: 'Okay, ich schau kurz nach. Ja, das Dokument ist da' })
  run.say({ type: 'input_audio_buffer.speech_started' })
  run.say({ type: 'response.output_audio_transcript.done', transcript: 'Okay, ich schau kurz nach. Ja, das Dokument ist da' })
  heard('i3', 'Okay, stopp')
  run.say({ type: 'input_audio_buffer.speech_started' })
  heard('i4', ', stopp, stopp')
  await waitFor(() => run.bubbles().open.user === 'Okay, stopp, stopp, stopp')
  assert.equal(run.stored.some(([role, text]) => role === 'user' && text.includes('stopp')), false)

  run.say({ type: 'response.output_audio_transcript.delta', delta: 'Alles klar.' })
  run.say({ type: 'response.output_audio_transcript.done', transcript: 'Alles klar.' })
  await waitFor(() => run.stored.length >= 5)

  assert.deepEqual(run.stored, EXPECTED)
  assert.deepEqual(run.bubbles().done, EXPECTED.filter(([role]) => role !== 'asked'))
  await run.close()
})

test('GPT-Live: a paused sentence and a barge-in each stay one message', async () => {
  const { applyLiveServerEvent } = await import('../src/adapters/openai.js')
  const { createCallerTurn } = await import('../src/callerTurn.js')
  const stored = []
  const caller = createCallerTurn({ emit: () => {}, store: (role, text) => stored.push([role, text]), holdMs: 0 })
  const state = {}
  const feed = (event) => applyLiveServerEvent(event, state, (name, payload) => {
    if (name === 'transcript') caller.turn(payload)
    if (name === 'interrupted') caller.spokeOver()
    if (name === 'delegate') {
      stored.push(['asked', caller.text() || payload.question])
      caller.asked()
    }
  })

  feed({ type: 'session.input_transcript.delta', delta: 'Ich habe ein Dokument namens Änderungsauftrag' })
  feed({ type: 'session.input_transcript.done', transcript: 'Ich habe ein Dokument namens Änderungsauftrag' })
  feed({ type: 'session.input_transcript.delta', delta: ', kannst du nachschauen?' })
  feed({ type: 'session.input_transcript.done', transcript: ', kannst du nachschauen?' })
  assert.deepEqual(stored, [])

  feed({ type: 'session.delegation.created', delegation: { id: 'd1', target: 'client', task: 'look' } })
  feed({ type: 'session.output_transcript.delta', delta: 'Okay, ich schau kurz nach. Ja, das Dokument ist da' })
  feed({ type: 'session.input_transcript.delta', delta: 'Okay, stopp' })
  feed({ type: 'session.interrupted' })
  feed({ type: 'session.input_transcript.done', transcript: 'Okay, stopp' })
  feed({ type: 'session.input_transcript.delta', delta: ', stopp, stopp' })
  feed({ type: 'session.input_transcript.done', transcript: ', stopp, stopp' })
  feed({ type: 'session.output_transcript.delta', delta: 'Alles klar.' })
  feed({ type: 'session.output_transcript.done', transcript: 'Alles klar.' })

  const whole = 'Ich habe ein Dokument namens Änderungsauftrag, kannst du nachschauen?'
  assert.deepEqual(stored, [
    ['asked', whole],
    ['user', whole],
    ['assistant', 'Okay, ich schau kurz nach. Ja, das Dokument ist da'],
    ['user', 'Okay, stopp, stopp, stopp'],
    ['assistant', 'Alles klar.'],
  ])
})
