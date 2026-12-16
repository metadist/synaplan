import { describe, expect, it } from 'vitest'
import {
  applyRunEvent,
  emptyRunCard,
  isLive,
  makesMedia,
  needsPerson,
  questionsFrom,
} from '@/services/chat/run/runCard'

const NOW = 1_800_000_000_000

function cardAfter(events: Array<[string, Record<string, unknown>]>) {
  const card = emptyRunCard('01RUN', NOW)
  for (const [event, data] of events) applyRunEvent(card, { event, data }, NOW + 5000)
  return card
}

describe('run card events', () => {
  it('takes the plan as the run last wrote it and drops lines without text', () => {
    const card = cardAfter([
      ['plan.updated', { items: [{ text: 'Read the offers', state: 'in_progress' }] }],
      [
        'plan.updated',
        {
          items: [
            { text: 'Read the offers', state: 'done' },
            { text: 'Compare prices', state: 'in_progress' },
            { text: '  ', state: 'pending' },
            { text: 'Write the comparison', state: 'no such state' },
          ],
        },
      ],
    ])

    expect(card.plan).toEqual([
      { text: 'Read the offers', state: 'done' },
      { text: 'Compare prices', state: 'in_progress' },
      { text: 'Write the comparison', state: 'pending' },
    ])
  })

  it('knows which tool runs now, and forgets it once its result came or the run waits', () => {
    const card = cardAfter([
      ['tool.call', { tool: 'web_search' }],
      ['tool.call', { tool: 'send_mail' }],
      ['tool.result', { tool: 'web_search' }],
    ])
    expect(card.calling).toEqual(['send_mail'])

    applyRunEvent(card, { event: 'run.waiting', data: { reason: 'approval' } }, NOW)
    expect(card.calling).toEqual([])
    applyRunEvent(card, { event: 'run.resumed', data: { decision: 'approved' } }, NOW)
    applyRunEvent(card, { event: 'tool.call', data: { tool: 'send_mail' } }, NOW)
    expect(card.calling).toEqual(['send_mail'])
    applyRunEvent(card, { event: 'run.ended', data: { status: 'completed' } }, NOW)
    expect(card.calling).toEqual([])
  })

  it('counts a tool once when the stream and the log both bring its call', () => {
    const card = emptyRunCard('run-1', NOW)
    const log = [
      { seq: 1, event: 'tool.call', data: { tool: 'send_mail' } },
      { seq: 2, event: 'run.waiting', data: { reason: 'approval' } },
      { seq: 3, event: 'run.resumed', data: { decision: 'approved' } },
      { seq: 4, event: 'tool.call', data: { tool: 'create_video' } },
    ]
    for (const event of log) applyRunEvent(card, event, NOW)
    expect(card.calling).toEqual(['create_video'])

    // The stream detached; the follower reads the log from its start.
    for (const event of log) applyRunEvent(card, event, NOW)
    expect(card.calling).toEqual(['create_video'])

    applyRunEvent(card, { seq: 5, event: 'tool.result', data: { tool: 'create_video' } }, NOW)
    applyRunEvent(card, { seq: 6, event: 'tool.call', data: { tool: 'web_search' } }, NOW)
    expect(card.calling).toEqual(['web_search'])
  })

  it('counts steps and never backwards', () => {
    const card = cardAfter([
      ['step', { step: 3 }],
      ['step', { step: 2 }],
    ])
    expect(card.steps).toBe(3)
  })

  it('waits for the person and goes on when they answered', () => {
    const card = cardAfter([['run.waiting', { reason: 'approval', tool: 'send_mail' }]])
    expect(card.status).toBe('waiting_for_you')
    expect(isLive(card.status)).toBe(true)

    applyRunEvent(card, { event: 'run.resumed', data: { decision: 'approved' } }, NOW)
    expect(card.status).toBe('running')
  })

  it('tells a run that makes media apart from one that waits for its person', () => {
    const card = cardAfter([['run.waiting', { reason: 'media', tool: 'wait_for_media' }]])
    expect(card.waitReason).toBe('media')
    expect(makesMedia(card)).toBe(true)
    expect(needsPerson(card)).toBe(false)

    applyRunEvent(card, { event: 'run.waiting', data: { reason: 'approval' } }, NOW)
    expect(needsPerson(card)).toBe(true)

    applyRunEvent(card, { event: 'run.resumed', data: { reason: 'media' } }, NOW)
    expect(card.waitReason).toBeNull()
    expect(makesMedia(card)).toBe(false)
  })

  it('ends with the status the run gives', () => {
    const card = cardAfter([
      ['tool.call', { tool: 'web_fetch' }],
      ['run.ended', { status: 'stopped', reason: 'stopped_by_user' }],
    ])

    expect(card.status).toBe('stopped')
    expect(isLive(card.status)).toBe(false)
    expect(card.finishedAt).toBe(NOW + 5000)
  })

  it('ignores events it does not know', () => {
    const card = cardAfter([
      ['run.wrap_up', { reason: 'circling' }],
      ['something.new', { any: 'thing' }],
    ])

    expect(card.status).toBe('running')
    expect(card.trail).toEqual([])
  })
  it('reads whether a question takes several answers', () => {
    const questions = questionsFrom([
      { id: 'a', text: 'A?', options: ['x', 'y'], multiple: true },
      { id: 'b', text: 'B?', options: ['x'], multiple: true },
      { id: 'c', text: 'C?', options: ['x', 'y'] },
    ])
    expect(questions?.map((question) => question.multiple)).toEqual([true, false, false])
  })
})
