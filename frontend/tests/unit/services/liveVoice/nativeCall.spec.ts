import { afterEach, describe, expect, it, vi } from 'vitest'
import { effectScope, nextTick, ref } from 'vue'
import { setNativeLiveCall } from '@/services/api/nativeLiveVoice'
import type { LivePhase } from '@/services/liveVoice/machine'
import { liveCallRuns, reportLiveCall } from '@/services/liveVoice/nativeCall'

type Bridge = { isAvailable: () => boolean; setCallActive?: (active: boolean) => void }
const host = globalThis as { SynaplanLiveVoice?: Bridge }

afterEach(() => {
  delete host.SynaplanLiveVoice
})

describe('live call seam to the binary', () => {
  it('starts when the call is up and stays through a redial', () => {
    expect(liveCallRuns(false, 'connecting')).toBe(false)
    expect(liveCallRuns(false, 'listening')).toBe(true)
    expect(liveCallRuns(true, 'connecting')).toBe(true)
    expect(liveCallRuns(true, 'ending')).toBe(true)
    expect(liveCallRuns(true, 'ended')).toBe(false)
    expect(liveCallRuns(true, 'idle')).toBe(false)
  })

  it('does nothing without the hook and survives a failing bridge', () => {
    expect(() => setNativeLiveCall(true)).not.toThrow()
    host.SynaplanLiveVoice = { isAvailable: () => true }
    expect(() => setNativeLiveCall(true)).not.toThrow()
    host.SynaplanLiveVoice = {
      isAvailable: () => true,
      setCallActive: () => {
        throw new Error('bridge down')
      },
    }
    expect(() => setNativeLiveCall(true)).not.toThrow()
  })

  it('reports each change once, and the end when its owner goes away', async () => {
    const setCallActive = vi.fn()
    host.SynaplanLiveVoice = { isAvailable: () => true, setCallActive }
    const phase = ref<LivePhase>('idle')
    const scope = effectScope()
    scope.run(() => reportLiveCall(phase))

    for (const next of [
      'connecting',
      'listening',
      'speaking',
      'connecting',
      'listening',
    ] as const) {
      phase.value = next
      await nextTick()
    }
    expect(setCallActive.mock.calls).toEqual([[true]])

    phase.value = 'ended'
    await nextTick()
    expect(setCallActive.mock.calls).toEqual([[true], [false]])

    phase.value = 'listening'
    await nextTick()
    scope.stop()
    expect(setCallActive.mock.calls).toEqual([[true], [false], [true], [false]])
  })
})
