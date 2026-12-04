import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  MAX_DROP_REDIALS,
  MAX_REDIALS,
  createRedialBudget,
  redialDelay,
} from '@/services/liveVoice/redial'

describe('live voice redial', () => {
  afterEach(() => vi.useRealTimers())

  it('waits longer with every try in a row', () => {
    expect(redialDelay(0)).toBe(500)
    expect(redialDelay(1)).toBe(2_000)
    expect(redialDelay(9)).toBe(5_000)
  })

  it('dials after the pause, runs out of tries in a row, and a turn refills them', () => {
    vi.useFakeTimers()
    const dials = createRedialBudget()
    const dial = vi.fn()

    dials.later(dial)
    vi.advanceTimersByTime(499)
    expect(dial).not.toHaveBeenCalled()
    vi.advanceTimersByTime(1)
    expect(dial).toHaveBeenCalledTimes(1)

    for (let attempt = 1; attempt < MAX_REDIALS; attempt += 1) dials.later(dial)
    expect(dials.left()).toBe(false)

    dials.turnArrived()
    expect(dials.left()).toBe(true)
  })

  it('does not dial once the wait was cancelled', () => {
    vi.useFakeTimers()
    const dials = createRedialBudget()
    const dial = vi.fn()

    dials.later(dial)
    dials.cancel()
    vi.advanceTimersByTime(10_000)

    expect(dial).not.toHaveBeenCalled()
  })

  it('brings back a connected call the provider ended, a few times per call', () => {
    const dials = createRedialBudget()
    for (let drop = 0; drop < MAX_DROP_REDIALS; drop += 1) {
      expect(dials.takeDrop('provider_error', true)).toBe(true)
    }
    dials.turnArrived()
    expect(dials.takeDrop('provider_error', true)).toBe(false)

    dials.reset()
    expect(dials.takeDrop('provider_error', true)).toBe(true)
  })

  it('leaves a call alone that never connected or ended for another reason', () => {
    const dials = createRedialBudget()
    expect(dials.takeDrop('provider_error', false)).toBe(false)
    for (const reason of [
      'user_end',
      'idle',
      'max_duration',
      'limit_budget',
      'capacity',
    ] as const) {
      expect(dials.takeDrop(reason, true)).toBe(false)
    }
  })
})
