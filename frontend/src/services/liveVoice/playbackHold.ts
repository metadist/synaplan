import { computed, shallowRef } from 'vue'

/**
 * The audio and video players that are playing right now. A live call reads
 * this to keep its microphone closed for as long as something plays: the
 * speaker would otherwise feed the file back into the call as if the person
 * were speaking.
 */
const playing = shallowRef<ReadonlySet<EventTarget>>(new Set())

export const mediaPlaying = computed(() => playing.value.size > 0)

function isStopped(player: EventTarget): boolean {
  if (!(player instanceof HTMLMediaElement)) return false
  return !player.isConnected || player.paused || player.ended
}

/** A player started. */
export function mediaStarted(player: EventTarget | null | undefined): void {
  if (!player || playing.value.has(player)) return
  playing.value = new Set([...playing.value, player])
}

/** A player paused, ended or left the page. */
export function mediaStopped(player: EventTarget | null | undefined): void {
  if (!player || !playing.value.has(player)) return
  playing.value = new Set([...playing.value].filter((item) => item !== player))
}

/** Drops players that were taken off the page without a pause event. */
export function dropStoppedMedia(): void {
  const left = [...playing.value].filter((item) => !isStopped(item))
  if (left.length !== playing.value.size) playing.value = new Set(left)
}
