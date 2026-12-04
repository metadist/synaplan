import assert from 'node:assert/strict'
import test from 'node:test'
import { WebSocketServer } from 'ws'
import { compatibleHeaders, createCompatibleAdapter } from '../src/adapters/compatible.js'
import { createGeminiAdapter } from '../src/adapters/gemini.js'
import { adapterKind } from '../src/adapters/index.js'
import { applyLiveServerEvent, commentaryChunks, COMMENTARY_CHUNK_BYTES, createOpenAiAdapter, mapOpenAiUsage } from '../src/adapters/openai.js'
import { createOpenAiRealtimeAdapter, realtimeSessionPayload } from '../src/adapters/realtime.js'
import { createXaiAdapter } from '../src/adapters/xai.js'
import { mapGeminiUsage } from '../src/adapters/gemini.js'

test('OpenAI adapter starts a stored-off client-delegation session', async () => {
  const seen = await oneShot(async (ws) => {
    const raw = await nextMessage(ws)
    const event = JSON.parse(raw.toString())
    assert.equal(event.type, 'session.start')
    assert.equal(event.session.store, false)
    assert.equal(event.session.delegation.type, 'client')
    assert.equal(event.session.model, 'gpt-live-1')
    assert.equal(event.session.audio.output.voice, 'marin')
    ws.send(JSON.stringify({ type: 'session.started', session: { id: 'sess_1' } }))
  })

  const adapter = createOpenAiAdapter({ url: seen.url, apiKey: 'sk-test' })
  await adapter.open({ model: 'gpt-live-1', instructions: 'Ask Synaplan.', voice: '', audio: { inRate: 24000 } })
  await adapter.close()
  seen.server.close()
})

test('OpenAI usage seconds are copied through', () => {
  assert.equal(mapOpenAiUsage({ seconds: 7 }).seconds, 7)
})

test('GPT-Live transcript pieces are kept without a done event', () => {
  let clock = 0
  const state = { now: () => clock }
  const turns = []
  let usage = null
  const emit = (name, payload) => {
    if (name === 'transcript') turns.push(payload)
    if (name === 'usage') usage = payload
  }
  applyLiveServerEvent({ type: 'session.input_transcript.delta', delta: 'What ' }, state, emit)
  clock = 300
  applyLiveServerEvent({ type: 'session.input_transcript.delta', delta: 'time is it?' }, state, emit)
  clock = 2000
  applyLiveServerEvent({ type: 'session.output_transcript.delta', delta: 'Four.' }, state, emit)
  applyLiveServerEvent({ type: 'session.closed', usage: { seconds: 7 } }, state, emit)
  assert.deepEqual(
    turns.map((turn) => [turn.role, turn.text, turn.final]),
    [
      ['user', 'What', false],
      ['user', 'What time is it?', false],
      ['user', 'What time is it?', true],
      ['assistant', 'Four.', false],
      ['assistant', 'Four.', true],
    ],
  )
  assert.equal(usage.seconds, 7)
})

test('GPT-Live keeps one message per speaker when their words interleave', () => {
  let clock = 0
  const state = { now: () => clock }
  const finals = []
  const emit = (name, payload) => {
    if (name === 'transcript' && payload.final) finals.push([payload.role, payload.text])
  }
  const words = [
    ['session.output_transcript.delta', 'Sure, '],
    ['session.input_transcript.delta', 'mhm '],
    ['session.output_transcript.delta', 'here is '],
    ['session.input_transcript.delta', 'okay '],
    ['session.output_transcript.delta', 'the plan.'],
  ]
  for (const [type, delta] of words) {
    applyLiveServerEvent({ type, delta }, state, emit)
    clock += 120
  }
  assert.deepEqual(finals, [])
  applyLiveServerEvent({ type: 'session.closed' }, state, emit)
  assert.deepEqual(finals, [
    ['assistant', 'Sure, here is the plan.'],
    ['user', 'mhm okay'],
  ])
})

test('Gemini adapter resumes on GoAway with the new handle', async () => {
  let connections = 0
  let resumed = null
  const server = new WebSocketServer({ port: 0, host: '127.0.0.1' })
  await listen(server)
  server.on('connection', (ws) => {
    connections += 1
    ws.on('message', (raw) => {
      const event = JSON.parse(raw.toString())
      if (connections === 1) {
        assert.equal(event.setup.tools[0].functionDeclarations[0].name, 'consult_synaplan')
        assert.deepEqual(event.setup.contextWindowCompression, { slidingWindow: {} })
        ws.send(JSON.stringify({ setupComplete: {} }))
        ws.send(JSON.stringify({ sessionResumptionUpdate: { newHandle: 'resume-1' } }))
        ws.send(JSON.stringify({ goAway: { timeLeft: '0s' } }))
        return
      }
      resumed = event.setup.sessionResumption.handle
      ws.send(JSON.stringify({ setupComplete: {} }))
    })
  })

  const adapter = createGeminiAdapter({ url: `ws://127.0.0.1:${server.address().port}` })
  await adapter.open({ model: 'gemini-3.8-live', instructions: 'Ask Synaplan.' })
  await waitFor(() => resumed === 'resume-1')
  assert.equal(adapter.resumptionHandle(), 'resume-1')
  adapter.close()
  server.close()
})

test('Gemini audio tokens are split out of the text totals', () => {
  const meter = mapGeminiUsage({
    promptTokenCount: 110,
    responseTokenCount: 80,
    promptTokensDetails: [{ modality: 'AUDIO', tokenCount: 100 }],
    responseTokensDetails: [{ modality: 'AUDIO', tokenCount: 70 }],
  })
  assert.equal(meter.audioInTokens, 100)
  assert.equal(meter.audioOutTokens, 70)
  assert.equal(meter.textInTokens, 10)
  assert.equal(meter.textOutTokens, 10)
})

test('adapter kind follows the model, not only the provider', () => {
  assert.equal(adapterKind('openai', 'gpt-live-1'), 'openai-live')
  assert.equal(adapterKind('openai', 'gpt-realtime-2.1'), 'openai-realtime')
  assert.equal(adapterKind('openai', 'gpt-realtime-2.1-mini'), 'openai-realtime')
  assert.equal(adapterKind('google', 'gemini-3.8-live-extended-thinking'), 'gemini')
  assert.equal(adapterKind('xai', 'grok-voice-3.0'), 'xai')
  assert.equal(adapterKind('compatible', 'qwen3-omni'), 'compatible')
})

test('a compatible endpoint speaks realtime and picks the auth header', async () => {
  assert.deepEqual(compatibleHeaders('none', 'secret'), {})
  assert.deepEqual(compatibleHeaders('bearer', ''), {})
  assert.deepEqual(compatibleHeaders('api-key', 'azure-key'), { 'api-key': 'azure-key' })
  assert.deepEqual(compatibleHeaders('bearer', 'sk-test'), { Authorization: 'Bearer sk-test' })

  const server = new WebSocketServer({ port: 0, host: '127.0.0.1' })
  await listen(server)
  let seen = null
  server.on('connection', (ws, request) => {
    assert.equal(request.headers['api-key'], 'azure-key')
    assert.equal(request.headers.authorization, undefined)
    ws.on('message', (raw) => {
      const event = JSON.parse(raw.toString())
      if (event.type !== 'session.update') return
      seen = event.session.model
      assert.equal(event.session.tools[0].name, 'consult_synaplan')
      ws.send(JSON.stringify({ type: 'session.updated' }))
    })
  })

  const adapter = createCompatibleAdapter({
    url: `ws://127.0.0.1:${server.address().port}`,
    apiKey: 'azure-key',
    auth: 'api-key',
    model: 'my-deployment',
  })
  await adapter.open({ model: 'qwen3-omni', instructions: 'Ask Synaplan.', audio: { inRate: 24000, outRate: 24000 } })
  assert.equal(seen, 'my-deployment')
  adapter.close()
  server.close()
})

test('Gemini sends the chosen voice', async () => {
  const seen = await oneShot(async (ws) => {
    const event = JSON.parse((await nextMessage(ws)).toString())
    assert.equal(event.setup.generationConfig.speechConfig.voiceConfig.prebuiltVoiceConfig.voiceName, 'Kore')
    ws.send(JSON.stringify({ setupComplete: {} }))
  })
  const adapter = createGeminiAdapter({ url: seen.url })
  await adapter.open({ model: 'gemini-3.8-live', instructions: 'Ask Synaplan.', voice: 'Kore' })
  adapter.close()
  seen.server.close()
})

test('GPT-Live forwards a voice other than the default', async () => {
  const seen = await oneShot(async (ws) => {
    const event = JSON.parse((await nextMessage(ws)).toString())
    assert.equal(event.type, 'session.start')
    assert.equal(event.session.audio.output.voice, 'quartz')
    ws.send(JSON.stringify({ type: 'session.started', session: { id: 'sess_q' } }))
  })
  const adapter = createOpenAiAdapter({ url: seen.url, apiKey: 'sk-test' })
  await adapter.open({ model: 'gpt-live-1', instructions: 'Ask Synaplan.', voice: 'quartz', audio: { inRate: 24000 } })
  await adapter.close()
  seen.server.close()
})

test('Realtime forwards a voice other than the default', async () => {
  const seen = await oneShot(async (ws) => {
    const event = JSON.parse((await nextMessage(ws)).toString())
    assert.equal(event.type, 'session.update')
    assert.equal(event.session.audio.output.voice, 'cedar')
    ws.send(JSON.stringify({ type: 'session.updated' }))
  })
  const adapter = createOpenAiRealtimeAdapter({ url: seen.url, apiKey: 'sk-test' })
  await adapter.open({
    model: 'gpt-realtime-2.1',
    instructions: 'Ask Synaplan.',
    voice: 'cedar',
    audio: { inRate: 24000, outRate: 24000 },
  })
  adapter.close()
  seen.server.close()
})

test('Gemini extended thinking uses the same live setup', async () => {
  const seen = await oneShot(async (ws) => {
    const event = JSON.parse((await nextMessage(ws)).toString())
    assert.equal(event.setup.model, 'models/gemini-3.8-live-extended-thinking')
    assert.equal(event.setup.tools[0].functionDeclarations[0].name, 'consult_synaplan')
    assert.equal(event.setup.generationConfig.speechConfig, undefined)
    // The provider closes the socket with 1007 when the level is missing.
    assert.deepEqual(event.setup.generationConfig.thinkingConfig, { thinkingLevel: 'LOW' })
    ws.send(JSON.stringify({ setupComplete: {} }))
  })
  const adapter = createGeminiAdapter({ url: seen.url })
  await adapter.open({ model: 'gemini-3.8-live-extended-thinking', instructions: 'Ask Synaplan.' })
  adapter.close()
  seen.server.close()
})

async function geminiCall(model) {
  const got = []
  let socket = null
  const server = new WebSocketServer({ port: 0, host: '127.0.0.1' })
  await listen(server)
  server.on('connection', (ws) => {
    socket = ws
    ws.on('message', (raw) => {
      const event = JSON.parse(raw.toString())
      if (event.setup) {
        got.push(event)
        ws.send(JSON.stringify({ setupComplete: {} }))
      } else if (!event.realtimeInput) got.push(event)
    })
  })
  const adapter = createGeminiAdapter({ url: `ws://127.0.0.1:${server.address().port}` })
  await adapter.open({ model, instructions: 'Ask Synaplan.' })
  return { adapter, got, server, say: (event) => socket.send(JSON.stringify(event)) }
}

test('Gemini Live sets no thinking level and schedules the tool answer for when it is idle', async () => {
  const { adapter, got, server, say } = await geminiCall('gemini-3.8-live')
  assert.equal(got[0].setup.generationConfig.thinkingConfig, undefined)
  const tools = []
  adapter.on('tool', (event) => tools.push(event))
  say({ toolCall: { functionCalls: [{ id: 'call-1', name: 'consult_synaplan', args: { question: 'Weather?' } }] } })
  await waitFor(() => tools.length === 1)
  adapter.inject({ kind: 'tool', id: 'call-1', name: 'consult_synaplan', text: 'Four degrees.' })
  await waitFor(() => got.length === 2)
  assert.deepEqual(got[1].toolResponse.functionResponses[0].response, { result: 'Four degrees.', scheduling: 'WHEN_IDLE' })
  adapter.close()
  server.close()
})

test('Gemini extended thinking gets the tool answer without a schedule', async () => {
  const { adapter, got, server, say } = await geminiCall('gemini-3.8-live-extended-thinking')
  const tools = []
  adapter.on('tool', (event) => tools.push(event))
  say({ toolCall: { functionCalls: [{ id: 'call-1', name: 'consult_synaplan', args: { question: 'Weather?' } }] } })
  await waitFor(() => tools.length === 1)
  adapter.inject({ kind: 'tool', id: 'call-1', name: 'consult_synaplan', text: 'Four degrees.' })
  await waitFor(() => got.length === 2)
  assert.deepEqual(got[1].toolResponse.functionResponses[0].response, { result: 'Four degrees.' })
  adapter.close()
  server.close()
})

test('Gemini drops the answer to a call the model cancelled', async () => {
  const { adapter, got, server, say } = await geminiCall('gemini-3.8-live')
  const tools = []
  adapter.on('tool', (event) => tools.push(event))
  say({ toolCall: { functionCalls: [{ id: 'call-1', name: 'consult_synaplan', args: { question: 'Weather?' } }] } })
  await waitFor(() => tools.length === 1)
  say({ toolCallCancellation: { ids: ['call-1'] } })
  await new Promise((resolve) => setTimeout(resolve, 30))
  adapter.inject({ kind: 'tool', id: 'call-1', name: 'consult_synaplan', text: 'Four degrees.' })
  await new Promise((resolve) => setTimeout(resolve, 30))
  assert.equal(got.length, 1)
  adapter.close()
  server.close()
})

test('Gemini says a typed answer once the model is idle', async () => {
  const { adapter, got, server, say } = await geminiCall('gemini-3.8-live')
  say({ serverContent: { modelTurn: { parts: [{ inlineData: { data: Buffer.alloc(4).toString('base64') } }] } } })
  await new Promise((resolve) => setTimeout(resolve, 30))
  adapter.speak('It is four degrees in Berlin.')
  await new Promise((resolve) => setTimeout(resolve, 30))
  assert.equal(got.length, 1)

  say({ serverContent: { turnComplete: true } })
  await waitFor(() => got.length === 2)
  const turn = got[1].clientContent
  assert.equal(turn.turnComplete, true)
  assert.equal(turn.turns[0].role, 'user')
  assert.match(turn.turns[0].parts[0].text, /It is four degrees in Berlin\.$/)
  adapter.close()
  server.close()
})

test('Gemini thinking tokens are billed as text output', () => {
  const meter = mapGeminiUsage({
    responseTokenCount: 80,
    thoughtsTokenCount: 197,
    responseTokensDetails: [{ modality: 'AUDIO', tokenCount: 70 }],
  })
  assert.equal(meter.audioOutTokens, 70)
  assert.equal(meter.textOutTokens, 207)
})

/** One reply of `seconds` of 24 kHz audio, sent at once like the provider does. */
function replyAudio(itemId, seconds) {
  return JSON.stringify({
    type: 'response.output_audio.delta',
    item_id: itemId,
    content_index: 0,
    delta: Buffer.alloc(24000 * 2 * seconds).toString('base64'),
  })
}

async function realtimeCall(make) {
  const got = []
  let socket = null
  let clock = 0
  const server = new WebSocketServer({ port: 0, host: '127.0.0.1' })
  await listen(server)
  server.on('connection', (ws) => {
    socket = ws
    ws.on('message', (raw) => {
      const event = JSON.parse(raw.toString())
      if (event.type === 'session.update') ws.send(JSON.stringify({ type: 'session.updated' }))
      else got.push(event)
    })
  })
  const adapter = make({ url: `ws://127.0.0.1:${server.address().port}`, apiKey: 'test', now: () => clock })
  const seen = []
  for (const name of ['audio', 'interrupted', 'speech', 'error']) adapter.on(name, () => seen.push(name))
  await adapter.open({ model: 'gpt-realtime-2.1', instructions: '', audio: { inRate: 24000, outRate: 24000 } })
  return { adapter, got, seen, server, say: (raw) => socket.send(raw), at: (ms) => { clock = ms } }
}

test('talking over a reply the listener still hears empties the player and truncates the item', async () => {
  const { adapter, got, seen, server, say, at } = await realtimeCall(createOpenAiRealtimeAdapter)
  say(replyAudio('item-1', 20))
  await waitFor(() => seen.includes('audio'))
  at(3200)
  say(JSON.stringify({ type: 'input_audio_buffer.speech_started' }))
  await waitFor(() => got.length === 1)
  assert.deepEqual(seen, ['audio', 'interrupted'])
  assert.deepEqual(got[0], {
    type: 'conversation.item.truncate',
    event_id: 'truncate_1',
    item_id: 'item-1',
    content_index: 0,
    audio_end_ms: 3200,
  })

  // What the provider still sends of that reply is not played, and a
  // refused truncate does not end the call.
  say(replyAudio('item-1', 1))
  say(JSON.stringify({ type: 'error', error: { event_id: null, code: 'invalid_value', message: 'Audio content of 3000ms is already shorter than 3200ms' } }))
  say(replyAudio('item-2', 1))
  await waitFor(() => seen.length === 3)
  assert.deepEqual(seen, ['audio', 'interrupted', 'audio'])
  adapter.close()
  server.close()
})

test('talking after the reply was heard to the end interrupts nothing', async () => {
  const { adapter, got, seen, server, say, at } = await realtimeCall(createOpenAiRealtimeAdapter)
  say(replyAudio('item-1', 2))
  await waitFor(() => seen.includes('audio'))
  at(2500)
  say(JSON.stringify({ type: 'input_audio_buffer.speech_started' }))
  await waitFor(() => seen.length === 2)
  assert.deepEqual(seen, ['audio', 'speech'])
  assert.deepEqual(got, [])
  adapter.close()
  server.close()
})

test('xAI repeats the finished transcript of one item and it is stored once', async () => {
  const { adapter, server, say } = await realtimeCall(createXaiAdapter)
  const finals = []
  adapter.on('transcript', (turn) => { if (turn.final) finals.push([turn.role, turn.text]) })
  const completed = (transcript) => JSON.stringify({
    type: 'conversation.item.input_audio_transcription.completed', item_id: 'msg-1', transcript,
  })
  say(completed('Wie wird'))
  say(completed('Wie wird das Wetter'))
  say(completed('Wie wird das Wetter morgen?'))
  say(JSON.stringify({ type: 'response.created' }))
  await waitFor(() => finals.length === 1)
  await new Promise((resolve) => setTimeout(resolve, 30))
  assert.deepEqual(finals, [['user', 'Wie wird das Wetter morgen?']])
  adapter.close()
  server.close()
})

test('xAI is asked for its own transcription model', () => {
  assert.equal(realtimeSessionPayload({ model: 'grok-voice-3.0' }, { transcriptionModel: 'grok-transcribe' }).audio.input.transcription.model, 'grok-transcribe')
  assert.equal(realtimeSessionPayload({ model: 'gpt-realtime-2.1' }).audio.input.transcription.model, 'gpt-4o-mini-transcribe')
})

test('Realtime adapter asks Synaplan and accumulates token usage', async () => {
  let socket = null
  const server = new WebSocketServer({ port: 0, host: '127.0.0.1' })
  await listen(server)
  server.on('connection', (ws) => {
    socket = ws
    ws.on('message', (raw) => {
      const event = JSON.parse(raw.toString())
      if (event.type !== 'session.update') return
      assert.equal(event.session.model, 'gpt-realtime-2.1')
      assert.equal(event.session.tools[0].name, 'consult_synaplan')
      assert.equal(event.session.audio.output.voice, 'marin')
      assert.equal(event.session.audio.input.turn_detection.type, 'server_vad')
      ws.send(JSON.stringify({ type: 'session.updated' }))
    })
  })

  const adapter = createOpenAiRealtimeAdapter({ url: `ws://127.0.0.1:${server.address().port}`, apiKey: 'sk-test' })
  const tools = []
  const usages = []
  adapter.on('tool', (event) => tools.push(event))
  adapter.on('usage', (meter) => usages.push({ ...meter }))
  await adapter.open({
    model: 'gpt-realtime-2.1',
    instructions: 'Ask Synaplan.',
    voice: 'marin',
    audio: { inRate: 24000, outRate: 24000 },
  })
  socket.send(JSON.stringify({
    type: 'response.done',
    response: { usage: { input_token_details: { audio_tokens: 12, text_tokens: 2, cached_tokens_details: { audio_tokens: 2 } }, output_token_details: { audio_tokens: 4, text_tokens: 1 } } },
  }))
  socket.send(JSON.stringify({
    type: 'response.done',
    response: { usage: { input_token_details: { audio_tokens: 3, text_tokens: 1 }, output_token_details: { audio_tokens: 1, text_tokens: 1 } } },
  }))
  socket.send(JSON.stringify({
    type: 'response.function_call_arguments.done',
    name: 'consult_synaplan',
    call_id: 'call-9',
    arguments: JSON.stringify({ question: 'What time is it?' }),
  }))
  await waitFor(() => tools.length === 1 && usages.length === 2)
  assert.equal(tools[0].question, 'What time is it?')
  assert.equal(usages[1].audioInTokens, 13)
  assert.equal(usages[1].audioCacheTokens, 2)
  assert.equal(usages[0].audioInTokens, 10)
  adapter.close()
  server.close()
})

test('xAI counts text items and does not invent token usage', async () => {
  let socket = null
  const server = new WebSocketServer({ port: 0, host: '127.0.0.1' })
  await listen(server)
  server.on('connection', (ws) => {
    socket = ws
    ws.on('message', (raw) => {
      const event = JSON.parse(raw.toString())
      if (event.type === 'session.update') ws.send(JSON.stringify({ type: 'session.updated' }))
    })
  })

  const adapter = createXaiAdapter({ url: `ws://127.0.0.1:${server.address().port}`, apiKey: 'xai-test' })
  const usages = []
  let finals = 0
  adapter.on('usage', (meter) => usages.push({ ...meter }))
  adapter.on('transcript', (turn) => {
    if (turn.final) finals += 1
  })
  await adapter.open({ model: 'grok-voice-3.0', instructions: 'Ask Synaplan.', audio: { inRate: 24000 } })
  socket.send(JSON.stringify({ type: 'conversation.item.added', item: { id: 'msg-1', type: 'message' } }))
  socket.send(JSON.stringify({ type: 'conversation.item.added', item: { id: 'msg-1', type: 'message' } }))
  socket.send(JSON.stringify({ type: 'conversation.item.added', item: { id: 'out-1', type: 'function_call_output' } }))
  socket.send(JSON.stringify({
    type: 'conversation.item.input_audio_transcription.updated',
    item_id: 'msg-1',
    transcript: 'What time is it?',
  }))
  socket.send(JSON.stringify({ type: 'conversation.item.done', item: { id: 'msg-1', type: 'message' } }))
  await waitFor(() => finals === 1 && usages.length >= 1)
  assert.equal(usages.at(-1).textItems, 1)
  assert.equal(usages.at(-1).audioInTokens, undefined)
  adapter.close()
  server.close()
})

function nextMessage(ws) {
  return new Promise((resolve) => ws.once('message', resolve))
}

async function oneShot(onConnection) {
  const server = new WebSocketServer({ port: 0, host: '127.0.0.1' })
  await listen(server)
  server.on('connection', (ws) => { void onConnection(ws) })
  return { server, url: `ws://127.0.0.1:${server.address().port}` }
}

function listen(server) {
  return new Promise((resolve) => {
    if (server.address()) resolve()
    else server.once('listening', resolve)
  })
}

async function waitFor(predicate) {
  const start = Date.now()
  while (!predicate()) {
    if (Date.now() - start > 3000) throw new Error('timed out')
    await new Promise((resolve) => setTimeout(resolve, 15))
  }
}

test('a long GPT-Live answer goes out as several commentary events under the limit', () => {
  const answer = 'Das Dokument **Änderungsauftrag.PDF** enthält eine Auftragsbestätigung [3], [4].\n### Positionen\n* Pos. 1: Geräteschrankumbau [13]. '.repeat(40)
  const chunks = commentaryChunks(answer)

  assert.ok(chunks.length > 1)
  assert.ok(chunks.every((chunk) => Buffer.byteLength(chunk, 'utf8') <= COMMENTARY_CHUNK_BYTES))
  assert.equal(chunks.join(' ').includes('**'), false)
  assert.equal(/\[\d/.test(chunks.join(' ')), false)
  assert.ok(chunks[0].startsWith('Das Dokument Änderungsauftrag.PDF enthält eine Auftragsbestätigung.'))
  assert.deepEqual(commentaryChunks('Ja, ich bin da.'), ['Ja, ich bin da.'])
  assert.deepEqual(commentaryChunks('Siehe [die Anleitung](https://example.com/a) [2].'), ['Siehe die Anleitung.'])
})

test('GPT-Live commentary chunks stay within the byte limit for dense Unicode', () => {
  const answer = Array.from({ length: 1000 }, (_, index) => String.fromCodePoint(0x800 + index)).join('')
  const chunks = commentaryChunks(answer)

  assert.ok(chunks.length > 1)
  assert.ok(chunks.every((chunk) => Buffer.byteLength(chunk, 'utf8') <= COMMENTARY_CHUNK_BYTES))
  assert.equal(chunks.join('').replaceAll(' ', ''), answer)
})
