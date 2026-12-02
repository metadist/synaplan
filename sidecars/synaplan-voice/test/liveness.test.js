import assert from 'node:assert/strict'
import { EventEmitter } from 'node:events'
import http from 'node:http'
import test from 'node:test'
import { WebSocket, WebSocketServer } from 'ws'
import { createGeminiAdapter, PENDING_AUDIO_FRAMES } from '../src/adapters/gemini.js'
import { createMockAdapter } from '../src/adapters/mock.js'
import { createOpenAiAdapter } from '../src/adapters/openai.js'
import { createPonger, watchSocket } from '../src/liveness.js'
import { createServer } from '../src/server.js'

const SECRET = 'test-secret'
const TICKET = 'eyJhbGciOiJIUzI1NiJ9.eyJzaWQiOjd9.c2lnbmF0dXJl'

class FakeSocket extends EventEmitter {
  constructor() {
    super()
    this.readyState = 1
    this.pings = 0
    this.terminated = false
  }

  ping() {
    this.pings += 1
  }

  terminate() {
    this.terminated = true
    this.readyState = 3
    this.emit('close')
  }
}

test('a socket that answered once and then goes quiet is closed', async () => {
  const socket = new FakeSocket()
  let dead = 0
  watchSocket(socket, { intervalMs: 10, onDead: () => { dead += 1 } })

  await waitFor(() => socket.pings === 1)
  socket.emit('pong')
  await waitFor(() => socket.terminated)

  assert.equal(dead, 1)
  assert.equal(socket.listenerCount('pong'), 0)
})

test('a socket that keeps answering stays open', async () => {
  const socket = new FakeSocket()
  socket.ping = () => {
    socket.pings += 1
    queueMicrotask(() => socket.emit('pong'))
  }
  const stop = watchSocket(socket, { intervalMs: 5, onDead: () => assert.fail('closed a live socket') })

  await waitFor(() => socket.pings >= 6)
  stop()

  assert.equal(socket.terminated, false)
})

test('a peer that never answers a ping keeps its call', async () => {
  const socket = new FakeSocket()
  const stop = watchSocket(socket, { intervalMs: 5, onDead: () => assert.fail('closed a peer without pong support') })

  await waitFor(() => socket.pings >= 6)
  stop()

  assert.equal(socket.terminated, false)
})

test('a flood of client pings earns one answer per gap', () => {
  const sent = []
  let at = 1000
  const pong = createPonger((frame) => sent.push(frame), { gapMs: 500, now: () => at })

  for (let n = 0; n < 50; n += 1) pong()
  assert.deepEqual(sent, [{ type: 'pong' }])

  at += 500
  pong()
  assert.equal(sent.length, 2)
})

test('Gemini hanging up in the middle of a call ends the call', async () => {
  const server = new WebSocketServer({ port: 0, host: '127.0.0.1' })
  await listen(server)
  let providerSide
  server.on('connection', (ws) => {
    providerSide = ws
    ws.on('message', () => ws.send(JSON.stringify({ setupComplete: {} })))
  })
  const adapter = createGeminiAdapter({ url: `ws://127.0.0.1:${server.address().port}` })
  const seen = []
  adapter.on('closed', () => seen.push('closed'))
  adapter.on('error', () => seen.push('error'))
  await adapter.open({ model: 'gemini-3.8-live', instructions: 'Ask Synaplan.' })

  providerSide.close(1011, 'deadline expired')
  await waitFor(() => seen.length > 0)

  assert.deepEqual(seen, ['closed'])
  server.close()
})

test('a Gemini move that the provider refuses ends the call instead of leaving it deaf', async () => {
  const server = new WebSocketServer({ port: 0, host: '127.0.0.1' })
  await listen(server)
  let connections = 0
  server.on('connection', (ws) => {
    connections += 1
    if (connections > 1) {
      ws.close(1007, 'invalid handle')
      return
    }
    ws.on('message', () => {
      ws.send(JSON.stringify({ setupComplete: {} }))
      ws.send(JSON.stringify({ sessionResumptionUpdate: { newHandle: 'resume-1' } }))
      ws.send(JSON.stringify({ goAway: { timeLeft: '0s' } }))
    })
  })
  const adapter = createGeminiAdapter({ url: `ws://127.0.0.1:${server.address().port}` })
  const seen = []
  adapter.on('closed', () => seen.push('closed'))
  adapter.on('error', (error) => seen.push(error.message))
  await adapter.open({ model: 'gemini-3.8-live', instructions: 'Ask Synaplan.' })

  await waitFor(() => seen.length > 0)

  assert.deepEqual(seen, ['provider_closed'])
  adapter.close()
  server.close()
})

test('what the caller says while Gemini moves the socket arrives on the new one', async () => {
  const server = new WebSocketServer({ port: 0, host: '127.0.0.1' })
  await listen(server)
  let connections = 0
  let release = null
  const audioOnSecond = []
  server.on('connection', (ws) => {
    connections += 1
    const mine = connections
    ws.on('message', (raw) => {
      const event = JSON.parse(raw.toString())
      if (mine === 1) {
        if (!event.setup) return
        ws.send(JSON.stringify({ setupComplete: {} }))
        ws.send(JSON.stringify({ sessionResumptionUpdate: { newHandle: 'resume-1' } }))
        ws.send(JSON.stringify({ goAway: { timeLeft: '0s' } }))
        return
      }
      if (event.setup) {
        release = () => ws.send(JSON.stringify({ setupComplete: {} }))
        return
      }
      if (event.realtimeInput) audioOnSecond.push(Buffer.from(event.realtimeInput.audio.data, 'base64')[0])
    })
  })
  const adapter = createGeminiAdapter({ url: `ws://127.0.0.1:${server.address().port}` })
  adapter.on('error', () => assert.fail('the move failed'))
  await adapter.open({ model: 'gemini-3.8-live', instructions: 'Ask Synaplan.' })
  await waitFor(() => release !== null)

  // More than the queue holds: the oldest frames go, the order stays.
  const total = PENDING_AUDIO_FRAMES + 5
  for (let n = 0; n < total; n += 1) adapter.sendAudio(Buffer.from([n % 256, 0]))
  assert.equal(audioOnSecond.length, 0)
  release()
  await waitFor(() => audioOnSecond.length === PENDING_AUDIO_FRAMES)

  assert.equal(audioOnSecond[0], 5)
  assert.equal(audioOnSecond.at(-1), (total - 1) % 256)
  adapter.close()
  server.close()
})

test('a provider socket that stops answering is reported and closed', async () => {
  const server = new WebSocketServer({ port: 0, host: '127.0.0.1', autoPong: false })
  await listen(server)
  let pings = 0
  server.on('connection', (ws) => {
    ws.on('ping', (data) => {
      pings += 1
      if (pings === 1) ws.pong(data)
    })
    ws.on('message', () => ws.send(JSON.stringify({ type: 'session.started' })))
  })
  const adapter = createOpenAiAdapter({ url: `ws://127.0.0.1:${server.address().port}`, pingMs: 20 })
  const seen = []
  adapter.on('error', (error) => seen.push(error.code))
  adapter.on('closed', () => seen.push('closed'))
  await adapter.open({ model: 'gpt-live-1', instructions: 'Ask Synaplan.', audio: { inRate: 24000 } })

  await waitFor(() => seen.includes('closed'))

  assert.deepEqual(seen, ['provider_unresponsive', 'closed'])
  for (const ws of server.clients) ws.terminate()
  server.close()
})

test('the gateway answers a client ping and says so in the ready frame', async () => {
  const backend = redeemingBackend(31)
  await listen(backend)
  const gateway = createServer({
    synaplanUrl: `http://127.0.0.1:${backend.address().port}`,
    secret: SECRET,
    tickSeconds: 0,
    idleSeconds: 0,
    adapterFor: (provider) => createMockAdapter(provider),
    log: () => {},
  })
  await listen(gateway)

  const client = new WebSocket(`ws://127.0.0.1:${gateway.address().port}/voice/ws?ticket=${TICKET}`)
  const frames = []
  client.on('message', (data, isBinary) => {
    if (!isBinary) frames.push(JSON.parse(data.toString()))
  })
  await once(client, 'open')
  await waitFor(() => frames.some((frame) => frame.type === 'ready'))
  for (let n = 0; n < 20; n += 1) client.send(JSON.stringify({ type: 'ping' }))
  await waitFor(() => frames.some((frame) => frame.type === 'pong'))
  await new Promise((resolve) => setTimeout(resolve, 60))

  assert.equal(frames.find((frame) => frame.type === 'ready').heartbeat, true)
  assert.equal(frames.filter((frame) => frame.type === 'pong').length, 1)

  client.terminate()
  gateway.close()
  backend.close()
})

test('a client that stops answering is closed and the call ends as a lost connection', async () => {
  const calls = []
  const logs = []
  const backend = redeemingBackend(32, calls)
  await listen(backend)
  let adapter
  const gateway = createServer({
    synaplanUrl: `http://127.0.0.1:${backend.address().port}`,
    secret: SECRET,
    tickSeconds: 0,
    idleSeconds: 0,
    pingMs: 25,
    finalUsageMs: 10,
    adapterFor: (provider) => {
      adapter = createMockAdapter(provider)
      return adapter
    },
    log: (fields) => logs.push(fields),
  })
  await listen(gateway)

  // Answers the first ping, then behaves like a phone that left the network.
  const client = new WebSocket(`ws://127.0.0.1:${gateway.address().port}/voice/ws?ticket=${TICKET}`, { autoPong: false })
  let pings = 0
  client.on('ping', (data) => {
    pings += 1
    if (pings === 1) client.pong(data)
  })
  await once(client, 'open')
  await waitFor(() => calls.some((call) => call.path.endsWith('/closed')))

  assert.equal(adapter.closed, true)
  assert.equal(JSON.parse(calls.find((call) => call.path.endsWith('/closed')).body).reason, 'network_lost')
  assert.equal(logs.some((line) => line.event === 'client_unresponsive'), true)

  client.terminate()
  gateway.close()
  backend.close()
})

test('a question Synaplan could not answer puts the call back to listening', async () => {
  const backend = redeemingBackend(33, [], { delegateStatus: 500 })
  await listen(backend)
  const gateway = createServer({
    synaplanUrl: `http://127.0.0.1:${backend.address().port}`,
    secret: SECRET,
    tickSeconds: 0,
    idleSeconds: 0,
    adapterFor: (provider) => {
      const adapter = createMockAdapter(provider)
      // An empty answer is not spoken, so no audio follows it.
      adapter.inject = (payload) => adapter.injects.push(payload)
      return adapter
    },
    log: () => {},
  })
  await listen(gateway)

  const client = new WebSocket(`ws://127.0.0.1:${gateway.address().port}/voice/ws?ticket=${TICKET}`)
  const states = []
  let ready = false
  client.on('message', (data, isBinary) => {
    if (isBinary) return
    const frame = JSON.parse(data.toString())
    if (frame.type === 'ready') ready = true
    if (frame.type === 'state') states.push(frame.state)
  })
  await once(client, 'open')
  await waitFor(() => ready)
  client.send(Buffer.from([0, 0, 1, 0]))
  await waitFor(() => states.includes('listening'))

  assert.deepEqual(states, ['thinking', 'listening'])

  client.terminate()
  gateway.close()
  backend.close()
})

function redeemingBackend(sessionId, calls = [], { delegateStatus = 200 } = {}) {
  return http.createServer((req, res) => {
    const chunks = []
    req.on('data', (chunk) => chunks.push(chunk))
    req.on('end', () => {
      calls.push({ path: String(req.url), body: Buffer.concat(chunks).toString() })
      if (req.url === '/internal/voice/tickets/redeem') {
        res.writeHead(200, { 'content-type': 'application/json' })
        res.end(JSON.stringify({
          sessionId,
          provider: 'mock-openai',
          model: 'gpt-live-1',
          voice: 'marin',
          instructions: 'Ask Synaplan.',
          allowedSeconds: 80,
          audio: { format: 'pcm16', inRate: 24000, outRate: 24000 },
        }))
        return
      }
      if (String(req.url).endsWith('/delegate')) {
        res.writeHead(delegateStatus, { 'content-type': 'application/json' })
        res.end(JSON.stringify(delegateStatus === 200 ? { text: 'It is four.' } : { error: 'failed' }))
        return
      }
      res.writeHead(200, { 'content-type': 'application/json' })
      res.end(JSON.stringify({ action: 'continue', allowedSeconds: 80, reason: '', ok: true }))
    })
  })
}

function listen(server) {
  // A WebSocketServer given a port listens on its own.
  if (typeof server.listen !== 'function') return once(server, 'listening')
  return new Promise((resolve) => server.listen(0, '127.0.0.1', resolve))
}

function once(target, event) {
  return new Promise((resolve) => target.once(event, resolve))
}

async function waitFor(predicate) {
  const start = Date.now()
  while (!predicate()) {
    if (Date.now() - start > 3000) throw new Error('timed out')
    await new Promise((resolve) => setTimeout(resolve, 5))
  }
}
