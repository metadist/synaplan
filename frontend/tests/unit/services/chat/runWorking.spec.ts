import { describe, expect, it } from 'vitest'
import { emptyRunCard, type RunCardState } from '@/services/chat/run/runCard'
import { planProgress, workedClock, workingScene } from '@/services/chat/run/runWorking'

const card = (over: Partial<RunCardState> = {}): RunCardState => ({
  ...emptyRunCard('01M9CQHZ8TTZT4GDPKQEQMQR78', 0),
  ...over,
})

describe('workingScene', () => {
  it('thinks while no tool runs', () => {
    expect(workingScene(card())).toBe('think')
    expect(workingScene(card({ calling: [] }))).toBe('think')
  })

  it('acts out the tool that runs first', () => {
    expect(workingScene(card({ calling: ['web_search', 'send_mail'] }))).toBe('search')
    expect(workingScene(card({ calling: ['read_document'] }))).toBe('read')
    expect(workingScene(card({ calling: ['create_document'] }))).toBe('make')
    expect(workingScene(card({ calling: ['create_image'] }))).toBe('media')
    expect(workingScene(card({ calling: ['send_mail'] }))).toBe('send')
    expect(workingScene(card({ calling: ['run_code'] }))).toBe('code')
    expect(workingScene(card({ calling: ['mcp__notion__fetch'] }))).toBe('tool')
  })

  it('makes media while the run waits for its pictures, films or speech', () => {
    expect(workingScene(card({ calling: ['wait_for_media'] }))).toBe('media')
    expect(workingScene(card({ status: 'waiting_for_you', waitReason: 'media' }))).toBe('media')
  })
})

describe('planProgress', () => {
  it('is null without a plan', () => {
    expect(planProgress([])).toBeNull()
  })

  it('counts what is done and half of the item underway', () => {
    expect(
      planProgress([
        { text: 'Find', state: 'done' },
        { text: 'Read', state: 'in_progress' },
        { text: 'Write', state: 'pending' },
        { text: 'Check', state: 'pending' },
      ])
    ).toEqual({ done: 1, total: 4, share: 0.375 })
  })

  it('is full once every item is done', () => {
    expect(
      planProgress([
        { text: 'Find', state: 'done' },
        { text: 'Read', state: 'done' },
      ])
    ).toEqual({ done: 2, total: 2, share: 1 })
  })
})

describe('workedClock', () => {
  it('reads like a clock', () => {
    expect(workedClock(0)).toBe('0:00')
    expect(workedClock(7_900)).toBe('0:07')
    expect(workedClock(754_000)).toBe('12:34')
    expect(workedClock(3_723_000)).toBe('1:02:03')
  })

  it('reads 0:00 for a start in the future', () => {
    expect(workedClock(-5_000)).toBe('0:00')
  })
})
