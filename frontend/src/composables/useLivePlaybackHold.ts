import { watch, type Ref } from 'vue'
import { mediaPlaying } from '@/services/liveVoice/playbackHold'

/**
 * Mutes a live call while an audio file or a video plays, and takes the mute
 * off again when it stops. A mute the person set, or took off, stays theirs.
 * `mayUnmute` is false while the call itself keeps the microphone closed.
 */
export function useLivePlaybackHold(
  inCall: Readonly<Ref<boolean>>,
  muted: Readonly<Ref<boolean>>,
  toggleMute: () => void,
  mayUnmute: () => boolean = () => true
): void {
  let mine = false

  watch([mediaPlaying, inCall], ([plays, live]) => {
    if (!live) {
      mine = false
      return
    }
    if (plays && !muted.value) {
      mine = true
      toggleMute()
    } else if (!plays && mine) {
      mine = false
      if (muted.value && mayUnmute()) toggleMute()
    }
  })

  watch(muted, (now) => {
    if (!now) mine = false
  })
}
