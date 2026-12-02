import assert from 'node:assert/strict'
import { test } from 'node:test'
import { createSpokenReply } from '../src/spokenReply.js'

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))

function reply(holdMs = 0) {
  const chat = []
  const spoken = createSpokenReply({
    pass: (turn) => chat.push([turn.text, turn.final]),
    retract: () => chat.push('retract'),
    holdMs,
  })
  const say = (text, final = false) => spoken.turn({ role: 'assistant', text, final })
  return { chat, spoken, say }
}

test('an answer nobody asked Synaplan for is passed as it is', () => {
  const { chat, say } = reply()
  say('Four')
  say('Four.', true)
  assert.deepEqual(chat, [['Four', false], ['Four.', true]])
})

test('what the voice says while Synaplan is asked stays out of the chat', () => {
  const { chat, spoken, say } = reply()
  spoken.asked()
  say('Moment,')
  say('Moment, ich erzähle dir gleich was.')
  spoken.answered()
  say('Moment, ich erzähle dir gleich was. Berlin hat')
  say('Moment, ich erzähle dir gleich was. Berlin hat 3,7 Millionen Einwohner.', true)
  assert.deepEqual(chat, [['Berlin hat', false], ['Berlin hat 3,7 Millionen Einwohner.', true]])
})

test('a bridge sentence that ends on its own leaves the answer whole', () => {
  const { chat, spoken, say } = reply()
  spoken.asked()
  say('One moment.')
  say('One moment.', true)
  spoken.answered()
  say('Berlin.')
  say('Berlin.', true)
  assert.deepEqual(chat, [['Berlin.', false], ['Berlin.', true]])
})

test('a sentence started just before Synaplan is asked is taken back', () => {
  const { chat, spoken, say } = reply()
  say('Let me check.')
  spoken.asked()
  say('Let me check. One moment.')
  spoken.answered()
  say('Let me check. One moment. It is sunny.', true)
  assert.deepEqual(chat, [['Let me check.', false], 'retract', ['It is sunny.', true]])
})

test('a sentence finished just before Synaplan is asked is dropped', async () => {
  const { chat, spoken, say } = reply(20)
  say('One moment.')
  say('One moment.', true)
  assert.deepEqual(chat, [['One moment.', false]])
  spoken.asked()
  assert.deepEqual(chat, [['One moment.', false], 'retract'])
  spoken.answered()
  say('It is sunny.', true)
  await sleep(40)
  assert.deepEqual(chat.at(-1), ['It is sunny.', true])
  assert.equal(chat.length, 3)
})

test('a finished answer is passed once nothing asks Synaplan', async () => {
  const { chat, say } = reply(20)
  say('Four.', true)
  assert.deepEqual(chat, [])
  await sleep(40)
  assert.deepEqual(chat, [['Four.', true]])
})

test('an earlier answer the caller has replied to is never taken for a bridge', () => {
  const { chat, spoken, say } = reply(1000)
  say('Four.')
  say('Four.', true)
  spoken.callerSpoke()
  spoken.asked()
  assert.deepEqual(chat, [['Four.', false], ['Four.', true]])
})

test('an open earlier answer is closed, and the bridge after it is hidden', () => {
  const { chat, spoken, say } = reply()
  say('Four.')
  spoken.callerSpoke()
  spoken.asked()
  say('Four. One moment.')
  spoken.answered()
  say('Four. One moment. Eight.', true)
  assert.deepEqual(chat, [['Four.', false], ['Four.', true], ['Eight.', true]])
})

test('the notice about a picture stays out of the chat', () => {
  const { chat, spoken, say } = reply()
  spoken.asked()
  say('Einen Moment.')
  spoken.answered(true)
  say('Einen Moment.', true)
  say('Ich erstelle das Bild jetzt.')
  say('Ich erstelle das Bild jetzt.', true)
  assert.deepEqual(chat, [])
  say('Gern geschehen.', true)
  assert.deepEqual(chat, [['Gern geschehen.', true]])
})

test('sentences of an answer said before a picture is made stay', () => {
  const { chat, spoken, say } = reply()
  spoken.asked()
  spoken.answered()
  say('Here is the plan.')
  spoken.callerSpoke()
  spoken.answered(true)
  say('Here is the plan. I am creating the image now.', true)
  assert.deepEqual(chat, [['Here is the plan.', false], ['Here is the plan.', true]])
})

test('a call that ends passes the turn that still waits', () => {
  const { chat, spoken, say } = reply(1000)
  say('Four.', true)
  spoken.end()
  assert.deepEqual(chat, [['Four.', true]])
})

function marked() {
  const chat = []
  const spoken = createSpokenReply({
    pass: (turn) => chat.push([turn.text, turn.final, turn.answer === true]),
    retract: () => chat.push('retract'),
    holdMs: 0,
  })
  const say = (text, final = false) => spoken.turn({ role: 'assistant', text, final })
  return { chat, spoken, say }
}

test('a reply the voice gives on its own is not marked as an answer', () => {
  const { chat, say } = marked()
  say('Fine, thanks!')
  say('Fine, thanks!', true)
  assert.deepEqual(chat, [['Fine, thanks!', false, false], ['Fine, thanks!', true, false]])
})

test('what Synaplan answered is marked, and the small talk after it is not', () => {
  const { chat, spoken, say } = marked()
  spoken.callerSpoke()
  spoken.asked()
  say('One moment.', true)
  spoken.answered()
  say('Berlin has')
  say('Berlin has 3.7 million people.', true)
  say('It is the largest German city.', true)
  spoken.callerSpoke()
  say('You are welcome.', true)
  assert.deepEqual(chat, [
    ['Berlin has', false, true],
    ['Berlin has 3.7 million people.', true, true],
    ['It is the largest German city.', true, true],
    ['You are welcome.', true, false],
  ])
})

test('an answer the caller talks over stays marked to its end', () => {
  const { chat, spoken, say } = marked()
  spoken.asked()
  spoken.answered()
  say('Berlin has')
  spoken.callerSpoke()
  say('Berlin has 3.7', true)
  say('Sure.', true)
  assert.deepEqual(chat, [['Berlin has', false, true], ['Berlin has 3.7', true, true], ['Sure.', true, false]])
})

test('a finished answer that waits keeps its mark when the caller speaks', async () => {
  const chat = []
  const spoken = createSpokenReply({
    pass: (turn) => chat.push([turn.text, turn.answer === true]),
    retract: () => {},
    holdMs: 20,
  })
  spoken.asked()
  spoken.answered()
  spoken.turn({ role: 'assistant', text: 'Berlin.', final: true })
  spoken.callerSpoke()
  await sleep(40)
  assert.deepEqual(chat, [['Berlin.', true]])
})
