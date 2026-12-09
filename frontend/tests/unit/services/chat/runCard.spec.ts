import { describe, expect, it } from 'vitest'
import {
  activityKey,
  applyRunEvent,
  emptyRunCard,
  isLive,
  runDuration,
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

  it('shows the tool that runs and goes back to thinking when it returns', () => {
    const card = cardAfter([['tool.call', { tool: 'web_search' }]])
    expect(card.activity).toEqual({ kind: 'tool', tool: 'web_search' })

    applyRunEvent(card, { event: 'tool.result', data: { tool: 'web_search', chars: 10 } }, NOW)
    expect(card.activity).toEqual({ kind: 'thinking' })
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

  it('ends with the status the run gives and stops showing activity', () => {
    const card = cardAfter([
      ['tool.call', { tool: 'web_fetch' }],
      ['run.ended', { status: 'stopped', reason: 'stopped_by_user' }],
    ])

    expect(card.status).toBe('stopped')
    expect(isLive(card.status)).toBe(false)
    expect(card.activity).toBeNull()
    expect(card.finishedAt).toBe(NOW + 5000)
  })

  it('marks the summary and the closing answer, and ignores events it does not know', () => {
    const card = cardAfter([
      ['notes.compacted', { at: 12 }],
      ['run.wrap_up', { reason: 'circling' }],
      ['something.new', { any: 'thing' }],
    ])

    expect(card.summarized).toBe(true)
    expect(card.activity).toEqual({ kind: 'wrapUp' })
    expect(card.status).toBe('running')
  })
})

describe('run card wording', () => {
  it('names the tools it knows and calls every other one a tool', () => {
    expect(activityKey({ kind: 'tool', tool: 'read_document' })).toBe('read_document')
    expect(activityKey({ kind: 'tool', tool: 'mcp__crm__delete_everything' })).toBe('tool')
    expect(activityKey({ kind: 'thinking' })).toBe('thinking')
    expect(activityKey(null)).toBeNull()
  })

  it('says a short run in seconds and a long one in minutes', () => {
    expect(runDuration(NOW, NOW + 400)).toEqual({ unit: 'seconds', value: 1 })
    expect(runDuration(NOW, NOW + 31_000)).toEqual({ unit: 'seconds', value: 31 })
    expect(runDuration(NOW, NOW + 24 * 60_000 + 20_000)).toEqual({ unit: 'minutes', value: 24 })
  })
})
