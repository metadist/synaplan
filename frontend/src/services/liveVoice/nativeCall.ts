import { onScopeDispose, watch, type Ref } from 'vue'
import { setNativeLiveCall } from '@/services/api/nativeLiveVoice'
import type { LivePhase } from './machine'

/**
 * Whether a call runs for the binary. It starts when the call is up, not
 * while it connects: the microphone permission may still be open then. It
 * stays through a redial, which connects again, and ends with the call.
 */
export function liveCallRuns(runs: boolean, phase: LivePhase): boolean {
  if (phase === 'idle' || phase === 'ended') return false
  return phase === 'connecting' ? runs : true
}

/** Reports the start and the end of a live call to the binary. */
export function reportLiveCall(phase: Ref<LivePhase>): void {
  let runs = false
  const report = (next: boolean) => {
    if (next === runs) return
    runs = next
    setNativeLiveCall(next)
  }
  watch(phase, (next) => report(liveCallRuns(runs, next)))
  onScopeDispose(() => report(false))
}
