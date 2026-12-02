import assert from 'node:assert/strict'
import { test } from 'node:test'
import { createCallerTurn } from '../src/callerTurn.js'

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))

function caller(holdMs = 0) {
  const frames = []
  const stored = []
  const turn = createCallerTurn({
    emit: (frame) => frames.push(frame),
    store: (role, text) => stored.push([role, text]),
    holdMs,
  })
  const say = (role, text, final = false) => turn.turn({ role, text, final })
  return { frames, stored, turn, say }
}

test('pauses do not split what the caller says before the reply', () => {
  const { frames, stored, say } = caller()
  say('user', 'Okay', false)
  say('user', 'Okay, stopp', true)
  say('user', ', stopp', false)
  say('user', ', stopp, stopp', true)

  assert.deepEqual(stored, [])
  assert.equal(frames.every((frame) => frame.final === false), true)
  assert.equal(frames.at(-1).text, 'Okay, stopp, stopp, stopp')

  say('assistant', 'Alles', false)
  assert.deepEqual(stored, [['user', 'Okay, stopp, stopp, stopp']])
  assert.deepEqual(frames.at(-2), { role: 'user', text: 'Okay, stopp, stopp, stopp', final: true })

  say('assistant', 'Alles klar.', true)
  assert.deepEqual(stored.at(-1), ['assistant', 'Alles klar.'])
})

test('what the caller says after the reply is a new message', () => {
  const { stored, say } = caller()
  say('user', 'First question', true)
  say('assistant', 'First answer', true)
  say('user', 'Second question', true)
  say('assistant', 'Second answer', true)

  assert.deepEqual(stored, [
    ['user', 'First question'],
    ['assistant', 'First answer'],
    ['user', 'Second question'],
    ['assistant', 'Second answer'],
  ])
})

test('a transcript that arrives after the reply started is stored before the reply', () => {
  const { stored, say } = caller()
  say('assistant', 'It is', false)
  say('user', 'What time is it?', true)
  say('assistant', 'It is noon.', true)

  assert.deepEqual(stored, [['user', 'What time is it?'], ['assistant', 'It is noon.']])
})

test('a reply the caller talked over does not close their message', () => {
  const { stored, turn, say } = caller()
  say('assistant', 'The document lists', false)
  turn.spokeOver()
  say('user', 'Okay, stopp', true)
  say('assistant', 'The document lists cabinets', true)
  say('user', ', stopp, stopp', true)

  assert.deepEqual(stored, [['assistant', 'The document lists cabinets']])

  say('assistant', 'Alles klar.', true)
  assert.deepEqual(stored.slice(1), [['user', 'Okay, stopp, stopp, stopp'], ['assistant', 'Alles klar.']])
})

test('speaking while no reply runs is not talking over one', () => {
  const { stored, turn, say } = caller()
  turn.spokeOver()
  say('assistant', 'It is', false)
  say('user', 'What time is it?', true)
  say('assistant', 'It is noon.', true)

  assert.deepEqual(stored[0], ['user', 'What time is it?'])
})

test('asking Synaplan stores the whole question first', () => {
  const { stored, turn, say } = caller()
  say('user', 'I have a document', true)
  say('user', 'can you look inside?', true)

  assert.equal(turn.text(), 'I have a document can you look inside?')
  turn.asked()
  assert.deepEqual(stored, [['user', 'I have a document can you look inside?']])
  assert.equal(turn.text(), '')
})

test('an unanswered message is stored after the hold time', async () => {
  const { stored, say } = caller(30)
  say('user', 'Hello?', true)
  await sleep(15)
  say('user', 'Anyone there?', true)
  await sleep(15)
  assert.deepEqual(stored, [])

  await sleep(40)
  assert.deepEqual(stored, [['user', 'Hello? Anyone there?']])
})

test('ending hands back what is not stored and stops the timer', async () => {
  const { stored, turn, say } = caller(20)
  say('user', 'Half a', true)
  say('user', 'sentence', false)

  assert.equal(turn.end(), 'Half a sentence')
  await sleep(40)
  assert.deepEqual(stored, [])
})
