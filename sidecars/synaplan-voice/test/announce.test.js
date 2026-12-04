import assert from 'node:assert/strict'
import test from 'node:test'
import { WebSocketServer } from 'ws'
import { createArtifactWatch, MAX_WATCHED_ARTIFACTS, readySentence } from '../src/announce.js'
import { applyLiveServerEvent, liveAnnouncement } from '../src/adapters/openai.js'
import { createOpenAiRealtimeAdapter } from '../src/adapters/realtime.js'
import { createCompatibleAdapter } from '../src/adapters/compatible.js'
import { createXaiAdapter } from '../src/adapters/xai.js'

const running = (messageId, type = 'video') => ({ type, state: 'running', messageId })

async function waitFor(predicate) {
  const start = Date.now()
  while (!predicate()) {
    if (Date.now() - start > 3000) throw new Error('timed out')
    await new Promise((resolve) => setTimeout(resolve, 5))
  }
}

test('a finished render is announced once, after it was still running', async () => {
  const states = ['running', 'running', 'completed']
  const said = []
  const watch = createArtifactWatch({
    check: async () => ({ type: 'video', state: states.shift() ?? 'completed' }),
    announce: (text) => said.push(text),
    isOver: () => false,
    pollMs: 1,
    shownWaitMs: 1,
  })

  watch(running(55))
  watch(running(55))
  await waitFor(() => said.length > 0)
  await new Promise((resolve) => setTimeout(resolve, 20))

  assert.deepEqual(said, ['The video you asked for is ready now. It is on the screen.'])
})

test('a finished picture is announced when the client shows it, not before', async () => {
  const said = []
  let asked = 0
  const watch = createArtifactWatch({
    check: async () => {
      asked += 1
      return { type: 'image', state: 'completed' }
    },
    announce: (text) => said.push(text),
    isOver: () => false,
    pollMs: 1,
    shownWaitMs: 60_000,
  })

  watch(running(8, 'image'))
  await waitFor(() => asked === 1)
  await new Promise((resolve) => setTimeout(resolve, 20))
  assert.deepEqual(said, [])

  watch.shown(8)
  watch.shown(8)
  assert.deepEqual(said, ['The image you asked for is ready now. It is on the screen.'])
})

test('a client that shows the picture before the next poll is asked about at once', async () => {
  const said = []
  let state = 'running'
  const watch = createArtifactWatch({
    check: async () => ({ type: 'image', state }),
    announce: (text) => said.push(text),
    isOver: () => false,
    pollMs: 60_000,
    shownWaitMs: 60_000,
  })

  watch(running(9, 'image'))
  state = 'completed'
  watch.shown(9)
  await waitFor(() => said.length > 0)

  assert.deepEqual(said, ['The image you asked for is ready now. It is on the screen.'])
})

test('a client that never reports is not waited for longer than the limit', async () => {
  const said = []
  const watch = createArtifactWatch({
    check: async () => ({ type: 'video', state: 'completed' }),
    announce: (text) => said.push(text),
    isOver: () => false,
    pollMs: 1,
    shownWaitMs: 5,
  })

  watch(running(10))
  watch.shown(999)
  await waitFor(() => said.length > 0)

  assert.equal(said.length, 1)
})

test('a failed render is said as failed', async () => {
  const said = []
  const watch = createArtifactWatch({
    check: async () => ({ type: 'image', state: 'failed' }),
    announce: (text) => said.push(text),
    isOver: () => false,
    pollMs: 1,
  })

  watch(running(7, 'image'))
  await waitFor(() => said.length > 0)

  assert.deepEqual(said, ['The image could not be created.'])
})

test('nothing is watched for a finished picture, an incognito row or a row Synaplan does not know', async () => {
  let asked = 0
  const said = []
  const watch = createArtifactWatch({
    check: async () => {
      asked += 1
      return { state: 'unknown' }
    },
    announce: (text) => said.push(text),
    isOver: () => false,
    pollMs: 1,
  })

  watch({ type: 'image', state: 'completed', messageId: 3 })
  watch({ type: 'image', state: 'running' })
  watch(running(9))
  await waitFor(() => asked === 1)
  await new Promise((resolve) => setTimeout(resolve, 20))

  assert.equal(asked, 1)
  assert.deepEqual(said, [])
})

test('an ended call says nothing more, and a failed check is asked again', async () => {
  let over = false
  let asked = 0
  const said = []
  const watch = createArtifactWatch({
    check: async () => {
      asked += 1
      if (asked === 1) throw new Error('offline')
      over = true
      return { type: 'video', state: 'completed' }
    },
    announce: (text) => said.push(text),
    isOver: () => over,
    pollMs: 1,
  })

  watch(running(4))
  await waitFor(() => asked === 2)
  await new Promise((resolve) => setTimeout(resolve, 20))

  assert.deepEqual(said, [])
})

test('a call watches a bounded number of renders', async () => {
  const asked = new Set()
  const watch = createArtifactWatch({
    check: async (id) => {
      asked.add(id)
      return { state: 'running' }
    },
    announce: () => {},
    isOver: () => asked.size >= MAX_WATCHED_ARTIFACTS,
    pollMs: 1,
  })

  for (let id = 1; id <= MAX_WATCHED_ARTIFACTS + 3; id++) watch(running(id))
  await waitFor(() => asked.size >= MAX_WATCHED_ARTIFACTS)
  await new Promise((resolve) => setTimeout(resolve, 20))

  assert.equal(asked.size, MAX_WATCHED_ARTIFACTS)
})

test('an unknown state has no sentence', () => {
  assert.equal(readySentence('video', 'unknown'), '')
  assert.equal(readySentence('results', 'completed'), 'What you asked for is ready now. It is on the screen.')
})

test('GPT-Live takes an announcement as commentary without a delegation', () => {
  assert.deepEqual(liveAnnouncement('The **image** is ready.', 2), {
    type: 'session.commentary.append',
    event_id: 'announce_2',
    delegation_id: null,
    content: 'The image is ready.',
  })
})

test('a refused GPT-Live announcement does not end the call', () => {
  const seen = []
  const emit = (name) => seen.push(name)
  applyLiveServerEvent({ type: 'error', error: { code: 'invalid', client_event_id: 'announce_1' } }, {}, emit)
  assert.deepEqual(seen, [])
  applyLiveServerEvent({ type: 'error', error: { code: 'invalid', client_event_id: 'evt_9' } }, {}, emit)
  assert.deepEqual(seen, ['error'])
})

test('audio the provider dropped for arriving too fast does not end the call', () => {
  const seen = []
  const emit = (name, payload) => seen.push([name, payload])
  applyLiveServerEvent({ type: 'error', error: { code: 'input_audio_rate_limit_exceeded', message: 'too quickly' } }, {}, emit)
  assert.deepEqual(seen, [['notice', 'input_audio_rate_limit_exceeded']])
})

test('Realtime says an announcement between turns and survives a refusal', async () => {
  let socket = null
  const got = []
  const server = new WebSocketServer({ port: 0, host: '127.0.0.1' })
  await new Promise((resolve) => server.on('listening', resolve))
  server.on('connection', (ws) => {
    socket = ws
    ws.on('message', (raw) => {
      const event = JSON.parse(raw.toString())
      if (event.type === 'session.update') ws.send(JSON.stringify({ type: 'session.updated' }))
      else got.push(event)
    })
  })

  const adapter = createOpenAiRealtimeAdapter({ url: `ws://127.0.0.1:${server.address().port}`, apiKey: 'sk-test' })
  const errors = []
  adapter.on('error', (error) => errors.push(error))
  await adapter.open({ model: 'gpt-realtime-2.1', instructions: '', voice: 'marin', audio: { inRate: 24000, outRate: 24000 } })

  socket.send(JSON.stringify({ type: 'response.created' }))
  await new Promise((resolve) => setTimeout(resolve, 30))
  adapter.announce('The video is ready.')
  await new Promise((resolve) => setTimeout(resolve, 30))
  assert.deepEqual(got, [])

  socket.send(JSON.stringify({ type: 'response.done', response: {} }))
  await waitFor(() => got.length === 2)
  assert.equal(got[0].type, 'conversation.item.create')
  assert.equal(got[0].item.role, 'system')
  assert.match(got[0].item.content[0].text, /The video is ready\.$/)
  assert.deepEqual(got[1], { type: 'response.create', event_id: 'announce_1' })

  socket.send(JSON.stringify({ type: 'error', error: { event_id: 'announce_1', code: 'conversation_already_has_active_response' } }))
  await new Promise((resolve) => setTimeout(resolve, 30))
  assert.deepEqual(errors, [])

  const notices = []
  adapter.on('notice', (code) => notices.push(code))
  socket.send(JSON.stringify({ type: 'error', error: { code: 'input_audio_rate_limit_exceeded' } }))
  await waitFor(() => notices.length === 1)
  assert.deepEqual(notices, ['input_audio_rate_limit_exceeded'])
  assert.deepEqual(errors, [])

  adapter.close()
  server.close()
})

test('a provider that is not known to take an announcement gets none', () => {
  assert.equal(createCompatibleAdapter({ url: 'ws://127.0.0.1:1' }).announce, undefined)
})

test('xAI is handed an announcement as a user item, because it ignores a system item', async () => {
  let socket = null
  const got = []
  const server = new WebSocketServer({ port: 0, host: '127.0.0.1' })
  await new Promise((resolve) => server.on('listening', resolve))
  server.on('connection', (ws) => {
    socket = ws
    ws.on('message', (raw) => {
      const event = JSON.parse(raw.toString())
      if (event.type === 'session.update') ws.send(JSON.stringify({ type: 'session.updated' }))
      else got.push(event)
    })
  })

  const adapter = createXaiAdapter({ url: `ws://127.0.0.1:${server.address().port}`, apiKey: 'xai-test' })
  await adapter.open({ model: 'grok-voice-3.0', instructions: '', audio: { inRate: 24000, outRate: 24000 } })
  assert.ok(socket)
  adapter.speak('It is four degrees in Berlin.')
  await waitFor(() => got.length === 2)
  assert.equal(got[0].item.role, 'user')
  assert.match(got[0].item.content[0].text, /It is four degrees in Berlin\.$/)
  assert.equal(got[1].type, 'response.create')

  adapter.close()
  server.close()
})
