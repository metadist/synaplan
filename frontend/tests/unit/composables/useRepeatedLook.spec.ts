import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import { defineComponent, h } from 'vue'
import { useRepeatedLook } from '@/composables/useRepeatedLook'

let visibility: DocumentVisibilityState = 'visible'
let online = true
let wrapper: VueWrapper | null = null

function start(look: () => Promise<number>, wanted = () => true) {
  const onReturn = vi.fn()
  let api!: ReturnType<typeof useRepeatedLook>
  wrapper = mount(
    defineComponent({
      setup() {
        api = useRepeatedLook({ wanted, look, onReturn })
        return () => h('div')
      },
    })
  )
  return { api, onReturn }
}
const showTab = (state: DocumentVisibilityState) => {
  visibility = state
  document.dispatchEvent(new Event('visibilitychange'))
}

beforeEach(() => {
  vi.useFakeTimers()
  visibility = 'visible'
  online = true
  vi.spyOn(document, 'visibilityState', 'get').mockImplementation(() => visibility)
  vi.spyOn(navigator, 'onLine', 'get').mockImplementation(() => online)
})
afterEach(() => {
  wrapper?.unmount()
  wrapper = null
  vi.useRealTimers()
  vi.restoreAllMocks()
})

describe('useRepeatedLook', () => {
  it('looks at once and again after the pause the look asked for', async () => {
    const look = vi.fn(async () => 1000)
    start(look)
    expect(look).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(999)
    expect(look).toHaveBeenCalledTimes(1)
    await vi.advanceTimersByTimeAsync(1)
    expect(look).toHaveBeenCalledTimes(2)
  })

  it('asks nothing when there is nothing to look at', async () => {
    const look = vi.fn(async () => 1000)
    start(look, () => false)
    window.dispatchEvent(new Event('online'))
    showTab('visible')
    await vi.advanceTimersByTimeAsync(60_000)
    expect(look).not.toHaveBeenCalled()
  })

  it('rests while the tab is hidden and looks at once when it is back', async () => {
    const look = vi.fn(async () => 1000)
    const { onReturn } = start(look)
    await vi.advanceTimersByTimeAsync(0)
    showTab('hidden')
    await vi.advanceTimersByTimeAsync(60_000)
    expect(look).toHaveBeenCalledTimes(1)
    showTab('visible')
    expect(onReturn).toHaveBeenCalledTimes(1)
    expect(look).toHaveBeenCalledTimes(2)
  })

  it('rests without a connection and looks at once when it is back', async () => {
    const look = vi.fn(async () => 1000)
    start(look)
    online = false
    await vi.advanceTimersByTimeAsync(60_000)
    expect(look).toHaveBeenCalledTimes(1)
    online = true
    window.dispatchEvent(new Event('online'))
    expect(look).toHaveBeenCalledTimes(2)
  })

  it('waits longer after each look that failed, up to half a minute, and starts over', async () => {
    let fails = true
    const look = vi.fn(async () => {
      if (fails) throw new Error('offline')
      return 1000
    })
    start(look)
    for (const pause of [5000, 10_000, 20_000, 30_000, 30_000]) {
      const before = look.mock.calls.length
      await vi.advanceTimersByTimeAsync(pause - 1)
      expect(look).toHaveBeenCalledTimes(before)
      await vi.advanceTimersByTimeAsync(1)
      expect(look).toHaveBeenCalledTimes(before + 1)
    }
    fails = false
    await vi.advanceTimersByTimeAsync(30_000)
    const before = look.mock.calls.length
    await vi.advanceTimersByTimeAsync(1000)
    expect(look).toHaveBeenCalledTimes(before + 1)
  })

  it('runs one look at a time and repeats it when something happened meanwhile', async () => {
    let finish: (pause: number) => void = () => {}
    const look = vi.fn(() => new Promise<number>((resolve) => (finish = resolve)))
    const { api } = start(look)
    api.lookNow()
    api.lookNow()
    expect(look).toHaveBeenCalledTimes(1)
    finish(5000)
    await vi.advanceTimersByTimeAsync(0)
    expect(look).toHaveBeenCalledTimes(2)
  })

  it('stops with the page', async () => {
    const look = vi.fn(async () => 1000)
    start(look)
    await vi.advanceTimersByTimeAsync(0)
    wrapper?.unmount()
    wrapper = null
    window.dispatchEvent(new Event('online'))
    await vi.advanceTimersByTimeAsync(60_000)
    expect(look).toHaveBeenCalledTimes(1)
  })
})
