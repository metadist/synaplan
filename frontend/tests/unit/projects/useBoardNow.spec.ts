import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope, type Ref } from 'vue'
import { readBoardNow, useBoardNow } from '@/composables/useBoardNow'

describe('the clock of a project board', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date(2026, 11, 21, 23, 58, 40))
  })
  afterEach(() => vi.useRealTimers())

  function reader(): { now: Ref<Date>; stop: () => void } {
    const scope = effectScope()
    const now = scope.run(() => useBoardNow()) as Ref<Date>
    return { now, stop: () => scope.stop() }
  }

  it('starts at the present moment', () => {
    const { now, stop } = reader()

    expect(now.value.getTime()).toBe(new Date(2026, 11, 21, 23, 58, 40).getTime())
    stop()
  })

  it('moves on with each full minute, so into the new day at midnight', () => {
    const { now, stop } = reader()

    vi.advanceTimersByTime(19_000)
    expect(now.value.getMinutes()).toBe(58)

    vi.advanceTimersByTime(2_000)
    expect(now.value.getMinutes()).toBe(59)

    vi.advanceTimersByTime(60_000)
    expect(now.value.getDate()).toBe(22)
    expect(now.value.getHours()).toBe(0)
    stop()
  })

  it('is read again when a page that ran no timer is seen again', () => {
    const { now, stop } = reader()

    vi.setSystemTime(new Date(2026, 11, 22, 7, 30))
    expect(now.value.getDate()).toBe(21)

    document.dispatchEvent(new Event('visibilitychange'))
    expect(now.value.getDate()).toBe(22)

    vi.setSystemTime(new Date(2026, 11, 23, 7, 30))
    window.dispatchEvent(new Event('focus'))
    expect(now.value.getDate()).toBe(23)
    stop()
  })

  it('is one clock for every reader and stops with the last one', () => {
    const first = reader()
    const second = reader()
    expect(second.now).toBe(first.now)

    first.stop()
    vi.advanceTimersByTime(60_000)
    expect(second.now.value.getMinutes()).toBe(59)

    second.stop()
    expect(vi.getTimerCount()).toBe(0)
    vi.setSystemTime(new Date(2026, 11, 22, 7, 30))
    document.dispatchEvent(new Event('visibilitychange'))
    expect(second.now.value.getDate()).toBe(21)
  })

  it('is fresh for a reader that comes after a pause without one', () => {
    reader().stop()
    vi.setSystemTime(new Date(2026, 11, 24, 9, 0))

    const { now, stop } = reader()
    expect(now.value.getDate()).toBe(24)
    stop()
  })

  it('reads the clock on request, for a list that has just changed', () => {
    const { now, stop } = reader()

    vi.setSystemTime(new Date(2026, 11, 21, 23, 59, 10))
    readBoardNow()
    expect(now.value.getSeconds()).toBe(10)
    stop()
  })
})
