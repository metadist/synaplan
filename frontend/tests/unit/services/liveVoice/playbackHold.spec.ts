import { beforeEach, describe, expect, it } from 'vitest'
import {
  dropStoppedMedia,
  mediaPlaying,
  mediaStarted,
  mediaStopped,
} from '@/services/liveVoice/playbackHold'

function player(paused = false): HTMLAudioElement {
  const audio = document.createElement('audio')
  Object.defineProperty(audio, 'paused', { value: paused, configurable: true })
  document.body.append(audio)
  return audio
}

describe('playbackHold', () => {
  beforeEach(() => {
    document.body.innerHTML = ''
    dropStoppedMedia()
  })

  it('counts as playing until the last player stops', () => {
    const first = player()
    const second = player()

    mediaStarted(first)
    mediaStarted(second)
    mediaStarted(second)
    expect(mediaPlaying.value).toBe(true)

    mediaStopped(first)
    expect(mediaPlaying.value).toBe(true)

    mediaStopped(second)
    expect(mediaPlaying.value).toBe(false)
  })

  it('ignores a stop for a player that never started', () => {
    mediaStopped(player())
    mediaStopped(null)
    expect(mediaPlaying.value).toBe(false)
  })

  it('drops a player that left the page without a pause', () => {
    const gone = player()
    const stays = player()
    mediaStarted(gone)
    mediaStarted(stays)

    gone.remove()
    dropStoppedMedia()
    expect(mediaPlaying.value).toBe(true)

    mediaStopped(stays)
    expect(mediaPlaying.value).toBe(false)
  })
})
