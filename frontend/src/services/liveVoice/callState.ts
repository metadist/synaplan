import { onScopeDispose, ref, watch, type Ref } from 'vue'
import type { LivePhase } from './machine'

/**
 * True while a live conversation runs in this window. The voice says what
 * happened there, so surfaces that would say it a second time stay quiet.
 */
export const liveCallActive = ref(false)

/** Keeps the flag in step with the conversation that owns `phase`. */
export function followLiveCall(phase: Ref<LivePhase>): void {
  watch(phase, (current) => (liveCallActive.value = current !== 'idle' && current !== 'ended'), {
    immediate: true,
  })
  onScopeDispose(() => (liveCallActive.value = false))
}
