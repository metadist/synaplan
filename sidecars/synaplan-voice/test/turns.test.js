import assert from 'node:assert/strict'
import test from 'node:test'

import { ASIDE_OVERLAP_MS, createTurnAssembler, isListeningSound, spokenText, TURN_SETTLE_MS } from '../src/turns.js'

function recorder(options = {}) {
  let clock = 0
  const events = []
  const turns = createTurnAssembler((turn) => events.push(turn), { now: () => clock, ...options })
  return {
    turns,
    events,
    finals: () => events.filter((turn) => turn.final).map((turn) => [turn.role, turn.text]),
    at: (ms) => {
      clock = ms
    },
  }
}

test('a turn streams every piece and ends once with the whole text', () => {
  const { turns, events, at } = recorder()
  turns.append('assistant', 'Hello ')
  at(200)
  turns.append('assistant', 'there.')
  turns.commit('assistant')
  assert.deepEqual(
    events.map((turn) => [turn.text, turn.final]),
    [
      ['Hello', false],
      ['Hello there.', false],
      ['Hello there.', true],
    ],
  )
})

test('the other speaker ends a turn only after it has gone quiet', () => {
  const { turns, finals, at } = recorder()
  turns.append('user', 'What time ')
  at(400)
  turns.append('assistant', 'It')
  assert.deepEqual(finals(), [])
  at(400 + TURN_SETTLE_MS)
  turns.append('assistant', ' is four.')
  assert.deepEqual(finals(), [['user', 'What time']])
})

test('sound tags are not words and never become a message', () => {
  const { turns, events } = recorder()
  turns.append('user', '[burp] [groan]')
  turns.commit('user')
  turns.append('assistant', '[hum] One moment.')
  turns.commit('assistant')
  assert.deepEqual(
    events.map((turn) => [turn.role, turn.text, turn.final]),
    [
      ['assistant', 'One moment.', false],
      ['assistant', 'One moment.', true],
    ],
  )
  assert.equal(spokenText('Okay [laughs] fine'), 'Okay fine')
})

test('a speaker who comes back after the other one starts a new turn', () => {
  const { turns, finals, at } = recorder()
  turns.append('user', 'First question.')
  at(100)
  turns.append('assistant', 'Answer.')
  at(100 + TURN_SETTLE_MS)
  turns.append('user', 'Second question.')
  turns.commitAll()
  assert.deepEqual(finals(), [
    ['user', 'First question.'],
    ['assistant', 'Answer.'],
    ['user', 'Second question.'],
  ])
})

test('a finished reply closes the open sentence so the next one is its own message', () => {
  const { turns, finals, at } = recorder()
  turns.append('user', 'Ich wollte mal kurz fragen')
  at(200)
  turns.append('assistant', 'Ja, bitte?')
  turns.commit('assistant')
  at(500)
  turns.append('user', 'Kannst du mir was über den Zweiten Weltkrieg erzählen?')
  turns.commit('user')
  assert.deepEqual(finals(), [
    ['user', 'Ich wollte mal kurz fragen'],
    ['assistant', 'Ja, bitte?'],
    ['user', 'Kannst du mir was über den Zweiten Weltkrieg erzählen?'],
  ])
})

test('a pause by the same speaker stays one turn', () => {
  const { turns, finals, at } = recorder()
  turns.append('assistant', 'One moment. ')
  at(6000)
  turns.append('assistant', 'Here it is.')
  turns.commitAll()
  assert.deepEqual(finals(), [['assistant', 'One moment. Here it is.']])
})

test('the provider text wins and a repeated done is ignored', () => {
  const { turns, finals } = recorder({ autoCommit: false })
  turns.replace('user', 'What tim')
  turns.commit('user', 'What time is it?')
  turns.commit('user', 'What time is it?')
  assert.deepEqual(finals(), [['user', 'What time is it?']])
})

test('explicit providers never end a turn on their own', () => {
  const { turns, finals, at } = recorder({ autoCommit: false })
  turns.append('user', 'Hello')
  at(10 * TURN_SETTLE_MS)
  turns.append('assistant', 'Hi')
  assert.deepEqual(finals(), [])
  assert.equal(turns.text('user'), 'Hello')
})

test('a listening sound is short and may be only a full stop', () => {
  for (const sound of [' Mhm', '.', ' Ja.', ' Mm-hm.', 'Okay', 'Ah ja.']) assert.equal(isListeningSound(sound), true, sound)
  for (const reply of ['Wenn du nach', 'Das ist richtig.', 'Selbstverständlich']) assert.equal(isListeningSound(reply), false, reply)
})

test('listening sounds made while the caller talks stay out of the chat', () => {
  // Recorded from GPT-Live 1.1 with moderate backchannels: the sounds
  // arrive between the caller's words like any other reply text.
  const { turns, events, finals, at } = recorder({ backchannels: true })
  turns.append('user', 'Also ich hatte heute')
  at(400)
  turns.append('assistant', ' Mhm')
  at(500)
  turns.append('assistant', '.')
  at(900)
  turns.append('user', ' drei lange Meetings')
  at(1300)
  turns.append('assistant', ' Ja.')
  at(1800)
  turns.append('user', ' und bin müde.')
  at(2100)
  turns.append('assistant', ' Mm-h')
  at(2150)
  turns.append('assistant', 'm.')
  at(2600)
  turns.append('user', ' Was hilft?')
  at(2900)
  turns.append('assistant', ' Wenn du nach')
  at(3000)
  turns.append('assistant', ' drei Meetings müde bist, hilft eine Pause.')
  turns.commitAll()

  assert.deepEqual(finals(), [
    ['user', 'Also ich hatte heute drei lange Meetings und bin müde. Was hilft?'],
    ['assistant', 'Wenn du nach drei Meetings müde bist, hilft eine Pause.'],
  ])
  assert.equal(events.some((turn) => turn.role === 'assistant' && /Mhm|Ja\.|Mm-h/.test(turn.text)), false)
})

test('a short answer the caller does not talk over is a reply', () => {
  const { turns, finals, at } = recorder({ backchannels: true })
  turns.append('user', 'Hörst du mich?')
  at(300)
  turns.append('assistant', ' Ja.')
  at(300 + ASIDE_OVERLAP_MS)
  turns.append('user', 'Gut.')
  turns.commitAll()
  assert.deepEqual(finals(), [
    ['user', 'Hörst du mich?'],
    ['assistant', 'Ja.'],
    ['user', 'Gut.'],
  ])
})

test('a short answer is written after the caller stays quiet, without another word', async () => {
  const events = []
  const turns = createTurnAssembler((turn) => events.push(turn), { backchannels: true, overlapMs: 20 })
  turns.append('user', 'Hörst du mich?')
  turns.append('assistant', ' Ja.')
  assert.equal(events.some((turn) => turn.role === 'assistant'), false)
  await new Promise((resolve) => setTimeout(resolve, 60))
  assert.deepEqual(events.at(-1), { role: 'assistant', text: 'Ja.', final: false })
})

test('without backchannels a short reply is written at once', () => {
  const { turns, events, at } = recorder()
  turns.append('user', 'Hörst du mich?')
  at(300)
  turns.append('assistant', ' Ja.')
  assert.deepEqual(events.at(-1), { role: 'assistant', text: 'Ja.', final: false })
})
