import assert from 'node:assert/strict'
import { test } from 'node:test'
import { createMuteTail } from '../src/mute.js'

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))

function tail(overrides = {}) {
  const seen = { frames: [], calls: [] }
  const instance = createMuteTail({
    rate: 24000,
    sendSilence: (frame) => seen.frames.push(frame),
    mute: () => seen.calls.push('mute'),
    unmute: () => seen.calls.push('unmute'),
    tailMs: 60,
    frameMs: 10,
    ...overrides,
  })
  return { seen, instance }
}

test('mute feeds silence first so the provider closes the spoken turn', async () => {
  const { seen, instance } = tail()
  instance.mute()

  assert.equal(seen.frames.length, 1)
  assert.deepEqual(seen.calls, [])
  assert.equal(seen.frames[0].length, 480)
  assert.equal(seen.frames[0].every((byte) => byte === 0), true)

  await sleep(120)
  assert.deepEqual(seen.calls, ['mute'])
  assert.equal(seen.frames.length >= 3, true)

  const after = seen.frames.length
  await sleep(40)
  assert.equal(seen.frames.length, after)
})

test('unmuting inside the tail never tells the provider about the mute', async () => {
  const { seen, instance } = tail()
  instance.mute()
  instance.unmute()
  const after = seen.frames.length

  await sleep(120)
  assert.deepEqual(seen.calls, [])
  assert.equal(seen.frames.length, after)
})

test('unmuting after the tail unmutes the provider once', async () => {
  const { seen, instance } = tail()
  instance.mute()
  await sleep(120)
  instance.unmute()
  instance.unmute()

  assert.deepEqual(seen.calls, ['mute', 'unmute'])
})

test('a direct connection sends no frames and delays the provider mute', async () => {
  const { seen, instance } = tail({ sendSilence: null })
  instance.mute()
  instance.mute()

  assert.deepEqual(seen.calls, [])
  await sleep(120)
  assert.deepEqual(seen.calls, ['mute'])
  assert.equal(seen.frames.length, 0)
})

test('stopping the tail ends the silence and the pending mute', async () => {
  const { seen, instance } = tail()
  instance.mute()
  instance.stop()
  const after = seen.frames.length

  await sleep(120)
  assert.deepEqual(seen.calls, [])
  assert.equal(seen.frames.length, after)
})
