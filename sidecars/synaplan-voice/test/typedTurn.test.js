import assert from 'node:assert/strict'
import http from 'node:http'
import test from 'node:test'
import { WebSocket } from 'ws'
import { createMockAdapter } from '../src/adapters/mock.js'
import { liveAnswer, ANNOUNCE_EVENT_PREFIX } from '../src/adapters/openai.js'
import { createServer } from '../src/server.js'
import { typedBody, typedStoredFrame } from '../src/session.js'
import { readTypedTurn, typedResult, TYPED_FILES_MAX, TYPED_FOLDER_MAX, TYPED_QUOTE_MAX, TYPED_TEXT_MAX } from '../src/typedTurn.js'

const SECRET = 'test-secret'
const TICKET = 'eyJhbGciOiJIUzI1NiJ9.eyJzaWQiOjd9.c2lnbmF0dXJl'

test('a typed message is read with its text and its files', () => {
  assert.deepEqual(readTypedTurn({ type: 'text', id: 'a-1', text: '  What is in this file?  ', fileIds: [12, 15, 12] }), {
    id: 'a-1',
    text: 'What is in this file?',
    fileIds: [12, 15],
  })
  assert.deepEqual(readTypedTurn({ type: 'text', text: 'Hello' }), { id: '', text: 'Hello', fileIds: [] })
  assert.deepEqual(readTypedTurn({ type: 'text', id: 'f', text: '', fileIds: [3] }), { id: 'f', text: '', fileIds: [3] })
})

test('a typed message that cannot be used is refused, not repaired', () => {
  assert.deepEqual(readTypedTurn({ type: 'text', id: 'x', text: '   ' }), { id: 'x', error: 'invalid' })
  assert.deepEqual(readTypedTurn({ type: 'text', id: 'x', text: 42 }), { id: 'x', error: 'invalid' })
  assert.deepEqual(readTypedTurn({ type: 'text', id: 'x', text: 'a'.repeat(TYPED_TEXT_MAX + 1) }), { id: 'x', error: 'too_long' })
  assert.equal(readTypedTurn({ type: 'text', text: 'a'.repeat(TYPED_TEXT_MAX) }).error, undefined)
  for (const fileIds of ['12', [0], [-4], [1.5], ['7'], [null], [Number.MAX_SAFE_INTEGER + 1], Array.from({ length: TYPED_FILES_MAX + 1 }, (_, i) => i + 1)]) {
    assert.deepEqual(readTypedTurn({ type: 'text', id: 'x', text: 'Hi', fileIds }), { id: 'x', error: 'invalid' })
  }
})

test('a typed message carries the quote and the knowledge folder of the composer', () => {
  const turn = readTypedTurn({ text: 'What does this mean?', quote: { text: '  the passage  ', messageId: 41 }, folder: 'Contracts 2026' })
  assert.deepEqual(turn.quote, { text: 'the passage', messageId: 41 })
  assert.equal(turn.folder, 'Contracts 2026')
  assert.deepEqual(readTypedTurn({ text: 'Hi', quote: { text: 'no source' } }).quote, { text: 'no source' })
  assert.deepEqual(readTypedTurn({ text: 'Hi', quote: null, folder: '' }), { id: '', text: 'Hi', fileIds: [] })
  assert.deepEqual(typedBody(turn), { typed: true, fileIds: [], quote: { text: 'the passage', messageId: 41 }, folder: 'Contracts 2026' })
  assert.deepEqual(typedBody({ fileIds: [3] }), { typed: true, fileIds: [3] })
})

test('a quote or folder that cannot be used refuses the message', () => {
  const quotes = ['text', [], {}, { text: 7 }, { text: '   ' }, { text: 'a'.repeat(TYPED_QUOTE_MAX + 1) }, { text: 'ok', messageId: 0 }, { text: 'ok', messageId: '41' }, { text: 'ok', messageId: 1.5 }]
  for (const quote of quotes) {
    assert.deepEqual(readTypedTurn({ id: 'x', text: 'Hi', quote }), { id: 'x', error: 'invalid' })
  }
  for (const folder of [7, {}, 'a'.repeat(TYPED_FOLDER_MAX + 1), 'two\nlines']) {
    assert.deepEqual(readTypedTurn({ id: 'x', text: 'Hi', folder }), { id: 'x', error: 'invalid' })
  }
})

test('an id the client made up is handed back only when it is a plain token', () => {
  assert.equal(readTypedTurn({ text: 'Hi', id: '<script>' }).id, '')
  assert.equal(readTypedTurn({ text: 'Hi', id: 'a'.repeat(65) }).id, '')
  assert.equal(readTypedTurn({ text: 'Hi', id: 7 }).id, '')
  assert.deepEqual(typedResult('a-1'), { type: 'text_result', id: 'a-1', accepted: true })
  assert.deepEqual(typedResult('a-1', 'busy'), { type: 'text_result', id: 'a-1', accepted: false, reason: 'busy' })
})

test('the chat row of a typed message is told to the client under the handle it sent', () => {
  assert.deepEqual(typedStoredFrame({ messageId: 41 }, 't-1'), { type: 'text_stored', id: 't-1', messageId: 41 })
  assert.deepEqual(typedStoredFrame({ messageId: 42 }, ''), { type: 'text_stored', id: '', messageId: 42 })
  assert.equal(typedStoredFrame({ messageId: null }, 't-1'), null)
  assert.equal(typedStoredFrame({ messageId: '41' }, 't-1'), null)
  assert.equal(typedStoredFrame({}, 't-1'), null)
})

test('the answer to a typed message goes to GPT-Live in pieces it takes, outside any delegation', () => {
  let number = 0
  const frames = liveAnswer(`${'A sentence that is long enough. '.repeat(20)}`, () => ++number)
  assert.equal(frames.length > 1, true)
  for (const frame of frames) {
    assert.equal(frame.type, 'session.commentary.append')
    assert.equal(frame.delegation_id, null)
    assert.equal(frame.event_id.startsWith(ANNOUNCE_EVENT_PREFIX), true)
    assert.equal(Buffer.byteLength(frame.content, 'utf8') <= 400, true)
  }
  assert.deepEqual(liveAnswer('   ', () => ++number), [])
})

async function call({ delegate }) {
  const calls = []
  const logs = []
  const backend = http.createServer((req, res) => {
    const chunks = []
    req.on('data', (chunk) => chunks.push(chunk))
    req.on('end', () => {
      const body = Buffer.concat(chunks).toString()
      let json = {}
      try {
        json = JSON.parse(body)
      } catch {
        json = {}
      }
      calls.push({ path: req.url, json })
      res.writeHead(200, { 'content-type': 'application/json' })
      if (req.url === '/internal/voice/tickets/redeem') {
        res.end(JSON.stringify({
          sessionId: 7,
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
        void delegate(json).then((answer) => res.end(JSON.stringify(answer)))
        return
      }
      res.end(JSON.stringify({ action: 'continue', allowedSeconds: 80, reason: '', ok: true }))
    })
  })
  await listen(backend)

  let adapter
  const gateway = createServer({
    synaplanUrl: `http://127.0.0.1:${backend.address().port}`,
    secret: SECRET,
    tickSeconds: 0,
    idleSeconds: 0,
    preambleHoldMs: 0,
    adapterFor: (provider) => {
      adapter = createMockAdapter(provider)
      return adapter
    },
    log: (fields) => logs.push(fields),
  })
  await listen(gateway)

  const client = new WebSocket(`ws://127.0.0.1:${gateway.address().port}/voice/ws?ticket=${TICKET}`)
  const frames = []
  client.on('message', (data, isBinary) => {
    frames.push(isBinary ? { binary: true } : JSON.parse(data.toString()))
  })
  await once(client, 'open')
  await waitFor(() => frames.some((frame) => frame.type === 'ready'))

  return {
    client,
    frames,
    calls,
    logs,
    adapter: () => adapter,
    close() {
      client.terminate()
      gateway.close()
      backend.close()
    },
  }
}

test('a typed message with a file is answered by Synaplan and said by the voice', async () => {
  const live = await call({
    delegate: async () => ({ text: 'The file is an invoice.', facts: [], artifact: null, messageId: 41 }),
  })
  live.client.send(JSON.stringify({ type: 'text', id: 't-1', text: 'What is in this file?', fileIds: [12] }))
  await waitFor(() => live.frames.some((frame) => frame.type === 'transcript' && frame.role === 'assistant' && frame.final))

  const asked = live.calls.find((item) => String(item.path).endsWith('/delegate'))
  assert.deepEqual(asked.json, { question: 'What is in this file?', typed: true, fileIds: [12] })
  assert.deepEqual(live.adapter().spoken, ['The file is an invoice.'])
  assert.deepEqual(live.adapter().injects, [])

  assert.deepEqual(live.frames.find((frame) => frame.type === 'text_result'), { type: 'text_result', id: 't-1', accepted: true })
  assert.deepEqual(live.frames.find((frame) => frame.type === 'state'), { type: 'state', state: 'thinking' })
  assert.deepEqual(live.frames.find((frame) => frame.type === 'text_stored'), { type: 'text_stored', id: 't-1', messageId: 41 })
  // A typed row is bound by its handle, never by matching a spoken bubble.
  assert.equal(live.frames.some((frame) => frame.type === 'stored' && frame.role === 'user'), false)
  await waitFor(() => live.frames.some((frame) => frame.type === 'text_done'))
  assert.deepEqual(live.frames.find((frame) => frame.type === 'text_done'), { type: 'text_done', id: 't-1' })
  const answer = live.frames.find((frame) => frame.type === 'transcript' && frame.role === 'assistant' && frame.final)
  assert.equal(answer.text, 'The file is an invoice.')
  assert.equal(answer.answer, true)
  // The person typed it, so the client draws that bubble itself.
  assert.equal(live.frames.some((frame) => frame.type === 'transcript' && frame.role === 'user'), false)
  assert.equal(live.logs.some((line) => JSON.stringify(line).includes('invoice')), false)
  assert.equal(live.logs.some((line) => JSON.stringify(line).includes('What is in this file?')), false)
  live.close()
})

test('a second typed message is refused while the first one is still being answered', async () => {
  let release
  const held = new Promise((resolve) => { release = resolve })
  const live = await call({
    delegate: async () => {
      await held
      return { text: 'Done.', facts: [], artifact: null }
    },
  })
  live.client.send(JSON.stringify({ type: 'text', id: 't-1', text: 'First' }))
  await waitFor(() => live.calls.some((item) => String(item.path).endsWith('/delegate')))
  live.client.send(JSON.stringify({ type: 'text', id: 't-2', text: 'Second' }))
  await waitFor(() => live.frames.filter((frame) => frame.type === 'text_result').length === 2)

  assert.deepEqual(live.frames.filter((frame) => frame.type === 'text_result')[1], {
    type: 'text_result',
    id: 't-2',
    accepted: false,
    reason: 'busy',
  })
  assert.equal(live.calls.filter((item) => String(item.path).endsWith('/delegate')).length, 1)

  release()
  await waitFor(() => live.adapter().spoken.length === 1)
  live.client.send(JSON.stringify({ type: 'text', id: 't-3', text: 'Third' }))
  await waitFor(() => live.adapter().spoken.length === 2)
  assert.equal(live.calls.filter((item) => String(item.path).endsWith('/delegate')).length, 2)
  live.close()
})

test('a typed message that is not valid never reaches Synaplan', async () => {
  const live = await call({ delegate: async () => ({ text: 'No.', facts: [], artifact: null }) })
  live.client.send(JSON.stringify({ type: 'text', id: 't-1', text: 'Hi', fileIds: ['12; DROP'] }))
  live.client.send(JSON.stringify({ type: 'text', id: 't-2', text: '' }))
  await waitFor(() => live.frames.filter((frame) => frame.type === 'text_result').length === 2)

  assert.deepEqual(live.frames.filter((frame) => frame.type === 'text_result').map((frame) => frame.reason), ['invalid', 'invalid'])
  assert.equal(live.calls.some((item) => String(item.path).endsWith('/delegate')), false)
  assert.deepEqual(live.adapter().spoken, [])
  live.close()
})

test('a provider that cannot be handed a sentence gets the answer written into the chat', async () => {
  const live = await call({ delegate: async () => ({ text: 'It is four.', facts: [], artifact: null }) })
  delete live.adapter().speak
  live.client.send(JSON.stringify({ type: 'text', id: 't-1', text: 'What time is it?' }))
  await waitFor(() => live.frames.some((frame) => frame.type === 'state' && frame.state === 'listening'))

  const answer = live.frames.find((frame) => frame.type === 'transcript' && frame.role === 'assistant')
  assert.deepEqual(answer, { type: 'transcript', role: 'assistant', text: 'It is four.', final: true, answer: true })
  await waitFor(() => live.calls.some((item) => String(item.path).endsWith('/transcript')))
  assert.equal(live.calls.find((item) => String(item.path).endsWith('/transcript')).json.turns[0].text, 'It is four.')
  live.close()
})

function listen(server) {
  return new Promise((resolve) => server.listen(0, '127.0.0.1', resolve))
}

function once(target, event) {
  return new Promise((resolve) => target.once(event, resolve))
}

async function waitFor(predicate) {
  const start = Date.now()
  while (!predicate()) {
    if (Date.now() - start > 3000) throw new Error('timed out')
    await new Promise((resolve) => setTimeout(resolve, 15))
  }
}
