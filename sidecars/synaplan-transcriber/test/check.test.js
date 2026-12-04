import assert from 'node:assert/strict'
import test from 'node:test'
import { WebSocket } from 'ws'
import { checkConnection, createAnswerCache, createRefusals, watchConnection } from '../src/check.js'
import { loadConfig } from '../src/config.js'
import { createApp } from '../src/server.js'

const SECRET = 'transcriber-secret-never-printed'

function config(overrides = {}) {
  return loadConfig({
    SYNAPLAN_URL: 'http://synaplan.test',
    SYNAPLAN_TRANSCRIBER_SECRET: SECRET,
    TRANSCRIBER_MODE: 'jitsi',
    TRANSCRIBER_AUTH_TOKEN: 'bridge-token',
    ...overrides,
  })
}

const OPENTALK = {
  TRANSCRIBER_MODE: 'opentalk',
  OPENTALK_CONTROLLER_URL: 'http://controller.test',
  OPENTALK_SERVICE_KEY: 'controller:secret',
  OPENTALK_INIT_KEY: 'transcription:secret',
  OPENTALK_LIVEKIT_URL: 'http://livekit.test',
}

function synaplanAnswers(status, body = {}) {
  const seen = []
  const fetchImpl = async (url, options) => {
    seen.push({ url, secret: options.headers['X-Transcriber-Secret'] })
    return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
  }
  return { seen, fetchImpl }
}

const ALL_ON = { jitsi: true, jitsiConnected: true, opentalk: true, speech: true }

test('Jitsi with everything in place passes and asks the check route with the secret', async () => {
  const { seen, fetchImpl } = synaplanAnswers(200, ALL_ON)
  const result = await checkConnection(config(), { fetchImpl })

  assert.equal(result.status, 200)
  assert.equal(result.body.ok, true)
  assert.deepEqual(result.body.problems, [])
  assert.equal(seen[0].url, 'http://synaplan.test/api/v1/plugins/synascriber/public/transcriber/check?app=jitsi')
  assert.equal(seen[0].secret, SECRET)
  assert.doesNotMatch(JSON.stringify(result.body), new RegExp(SECRET))
})

test('each answer from Synaplan becomes one sentence to act on', async () => {
  const cases = [
    [403, { error: 'not_allowed' }, /refused the secret/],
    [503, { error: 'not_configured' }, /no transcriber secret yet/],
    [404, {}, /no meeting-notes check/],
    [500, {}, /HTTP 500/],
    [200, { ...ALL_ON, jitsi: false }, /Jitsi part is off/],
    [200, { ...ALL_ON, jitsiConnected: false }, /cannot use Jitsi's Prosody/],
  ]
  for (const [status, body, sentence] of cases) {
    const result = await checkConnection(config(), synaplanAnswers(status, body))
    assert.equal(result.status, 503, `HTTP ${status} ${JSON.stringify(body)}`)
    assert.equal(result.body.ok, false)
    assert.equal(result.body.problems.length, 1)
    assert.match(result.body.problems[0], sentence)
  }
})

test('Synaplan that does not answer names the address', async () => {
  const fetchImpl = async () => {
    throw new Error('connect ECONNREFUSED')
  }
  const result = await checkConnection(config(), { fetchImpl })

  assert.equal(result.status, 503)
  assert.equal(result.body.synaplanAccepts, false)
  assert.match(result.body.problems[0], /http:\/\/synaplan\.test does not answer \(connect ECONNREFUSED\)/)
})

test('OpenTalk looks at the OpenTalk switch, not at Jitsi', async () => {
  const off = await checkConnection(config(OPENTALK), synaplanAnswers(200, { ...ALL_ON, jitsi: false, jitsiConnected: false, opentalk: false }))
  assert.equal(off.status, 503)
  assert.match(off.body.problems[0], /OpenTalk part is off/)

  const on = await checkConnection(config(OPENTALK), synaplanAnswers(200, { ...ALL_ON, jitsi: false, jitsiConnected: false }))
  assert.equal(on.status, 200)
  assert.equal(on.body.mode, 'opentalk')
})

test('a speech server without /health is a note, not a failure', async () => {
  const result = await checkConnection(config(), synaplanAnswers(200, { ...ALL_ON, speech: false }))

  assert.equal(result.status, 200)
  assert.equal(result.body.notes.length, 1)
  assert.match(result.body.notes[0], /speech server/)
})

test('a refused key shows until the meeting app calls with the right one', async () => {
  const refusals = createRefusals(() => new Date('2026-12-03T10:00:00Z'))
  const answers = synaplanAnswers(200, ALL_ON)

  refusals.note('jitsi')
  const refused = await checkConnection(config(), { refusals, fetchImpl: answers.fetchImpl })
  assert.equal(refused.status, 503)
  assert.match(refused.body.problems[0], /2026-12-03T10:00:00.000Z with a token this service refused/)

  refusals.accepted('jitsi')
  assert.equal((await checkConnection(config(), { refusals, fetchImpl: answers.fetchImpl })).status, 200)
})

test('an Element-only service and a missing secret are reported without asking Synaplan', async () => {
  const { seen, fetchImpl } = synaplanAnswers(200, ALL_ON)
  const element = await checkConnection(
    loadConfig({ SYNAPLAN_URL: 'http://synaplan.test', SYNAPLAN_API_KEY: 'sk', TRANSCRIBER_MODE: 'element' }),
    { fetchImpl },
  )
  assert.equal(element.status, 503)
  assert.match(element.body.problems[0], /Element only/)

  const noSecret = await checkConnection(
    loadConfig({ SYNAPLAN_URL: 'http://synaplan.test', SYNAPLAN_API_KEY: 'sk', TRANSCRIBER_MODE: 'jitsi', TRANSCRIBER_AUTH_TOKEN: 't' }),
    { fetchImpl },
  )
  assert.match(noSecret.body.problems[0], /SYNAPLAN_TRANSCRIBER_SECRET is not set/)
  assert.deepEqual(seen, [])
})

test('/check reports a bridge that came with the wrong token', async () => {
  const lines = []
  const { fetchImpl } = synaplanAnswers(200, ALL_ON)
  const server = createApp(config(), { plugin: {}, fetchImpl, log: (line) => lines.push(line) })
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve))
  const host = `127.0.0.1:${server.address().port}`
  try {
    assert.equal((await fetch(`http://${host}/check`)).status, 200)

    const status = await new Promise((resolve, reject) => {
      const ws = new WebSocket(`ws://${host}/transcribe?sessionId=standup`, { headers: { Authorization: 'Bearer wrong' } })
      ws.on('open', () => reject(new Error('a wrong token opened the socket')))
      ws.on('unexpected-response', (_request, response) => resolve(response.statusCode))
      ws.on('error', () => {})
    })
    assert.equal(status, 401)
    assert.ok(lines.some((line) => /Compare Jicofo's Authorization header/.test(line)))
    assert.ok(lines.every((line) => !line.includes('wrong') && !line.includes('bridge-token')))

    const check = await fetch(`http://${host}/check`)
    assert.equal(check.status, 503)
    const body = await check.json()
    assert.match(body.problems[0], /Jitsi's bridge called at .* with a token this service refused/)
    assert.doesNotMatch(JSON.stringify(body), /bridge-token|transcriber-secret-never-printed/)
  } finally {
    server.close()
  }
})

test('a Synaplan without a speech server is a problem, not a note', async () => {
  const { fetchImpl } = synaplanAnswers(200, { ...ALL_ON, speech: false, speechConfigured: false })
  const result = await checkConnection(config(), { fetchImpl })

  assert.equal(result.status, 503)
  assert.match(result.body.problems.join(' '), /no speech server yet/)
  assert.deepEqual(result.body.notes, [])
})

test('a burst of /check requests asks Synaplan once until the answer is old', async () => {
  let clock = 1000
  let calls = 0
  let release
  const gate = new Promise((resolve) => {
    release = resolve
  })
  const fetchImpl = async () => {
    calls += 1
    await gate
    return new Response(JSON.stringify(ALL_ON), { status: 200, headers: { 'Content-Type': 'application/json' } })
  }
  const answers = createAnswerCache({ ttlMs: 10000, now: () => clock })

  const burst = Array.from({ length: 5 }, () => checkConnection(config(), { fetchImpl, answers }))
  release()
  const results = await Promise.all(burst)
  assert.equal(calls, 1)
  assert.ok(results.every((result) => result.body.ok))

  clock += 9000
  await checkConnection(config(), { fetchImpl, answers })
  assert.equal(calls, 1)

  clock += 2000
  await checkConnection(config(), { fetchImpl, answers })
  assert.equal(calls, 2)
})

test('a refused key shows at once even while the answer from Synaplan is kept', async () => {
  const { seen, fetchImpl } = synaplanAnswers(200, ALL_ON)
  const refusals = createRefusals()
  const answers = createAnswerCache({ now: () => 0 })

  assert.equal((await checkConnection(config(), { fetchImpl, refusals, answers })).body.ok, true)
  refusals.note('jitsi')
  const after = await checkConnection(config(), { fetchImpl, refusals, answers })
  assert.equal(after.body.ok, false)
  assert.equal(seen.length, 1)
})

test('OpenTalk tells Synaplan which meeting app asks', async () => {
  const { seen, fetchImpl } = synaplanAnswers(200, ALL_ON)
  await checkConnection(config(OPENTALK), { fetchImpl })

  assert.match(seen[0].url, /\/transcriber\/check\?app=opentalk$/)
})

function watched(results) {
  const lines = []
  let tick = null
  const answers = [...results]
  const watch = watchConnection(config(), {
    check: async () => answers.shift(),
    log: (line) => lines.push(line),
    schedule: (fn) => {
      tick = fn
      return { unref() {} }
    },
  })
  return { lines, watch, tick: () => tick() }
}

test('the service logs the check when it starts, and again only when the result changes', async () => {
  const ok = { body: { ok: true, problems: [] } }
  const off = { body: { ok: false, problems: ['In Synaplan the Jitsi part is off.'] } }
  const { lines, watch } = watched([ok, ok, off, off, ok])

  await new Promise((resolve) => setImmediate(resolve))
  await watch.run()
  await watch.run()
  await watch.run()
  await watch.run()

  assert.deepEqual(lines, [
    'Synaplan check: OK. Synaplan at http://synaplan.test accepts this service.',
    'Synaplan check: In Synaplan the Jitsi part is off.',
    'Synaplan check: OK. Synaplan at http://synaplan.test accepts this service.',
  ])
})

test('a token the server refused shows in the next watched check', async () => {
  const lines = []
  const refusals = createRefusals()
  const { fetchImpl } = synaplanAnswers(200, ALL_ON)
  const server = createApp(config(), { plugin: {}, fetchImpl, refusals, log: () => {} })
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve))
  const host = `127.0.0.1:${server.address().port}`
  const watch = watchConnection(config(), { refusals, fetchImpl, log: (line) => lines.push(line), schedule: () => ({ unref() {} }) })
  try {
    await watch.run()
    assert.deepEqual(lines, ['Synaplan check: OK. Synaplan at http://synaplan.test accepts this service.'])

    await new Promise((resolve) => {
      const ws = new WebSocket(`ws://${host}/transcribe?sessionId=standup`, { headers: { Authorization: 'Bearer wrong' } })
      ws.on('unexpected-response', () => resolve())
      ws.on('error', () => {})
    })
    await watch.run()

    assert.equal(lines.length, 2)
    assert.match(lines[1], /^Synaplan check: Jitsi's bridge called at .* with a token this service refused/)
  } finally {
    watch.stop()
    server.close()
  }
})

test('without a secret or a meeting app nothing is watched', async () => {
  const configs = [
    loadConfig({ SYNAPLAN_URL: 'http://synaplan.test', SYNAPLAN_API_KEY: 'sk', TRANSCRIBER_MODE: 'element' }),
    loadConfig({ SYNAPLAN_URL: 'http://synaplan.test', SYNAPLAN_API_KEY: 'sk', TRANSCRIBER_MODE: 'jitsi', TRANSCRIBER_AUTH_TOKEN: 't' }),
  ]
  for (const quiet of configs) {
    let asked = false
    const watch = watchConnection(quiet, {
      check: async () => {
        asked = true
        return { body: { ok: true, problems: [] } }
      },
      log: () => {},
      schedule: () => assert.fail('nothing to schedule'),
    })
    await watch.run()
    assert.equal(asked, false)
  }
})
