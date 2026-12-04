import { describe, expect, it, vi } from 'vitest'
import { followVoice, QUIET_MS } from '@/services/liveVoice/voiceActivity'

function setup() {
  const handlers = { onOutLevel: vi.fn(), onAudioOut: vi.fn(), onPlaybackIdle: vi.fn() }
  return { handlers, heard: followVoice(handlers) }
}

describe('followVoice', () => {
  it('passes every level on and stays quiet on a silent track', () => {
    const { handlers, heard } = setup()
    heard(0, 0)
    heard(0.01, 5000)
    expect(handlers.onOutLevel).toHaveBeenCalledTimes(2)
    expect(handlers.onAudioOut).not.toHaveBeenCalled()
    expect(handlers.onPlaybackIdle).not.toHaveBeenCalled()
  })

  it('reports the voice while it sounds and its end once after the quiet stretch', () => {
    const { handlers, heard } = setup()
    heard(0.4, 1000)
    heard(0.3, 1100)
    expect(handlers.onAudioOut).toHaveBeenCalledTimes(2)

    heard(0, 1100 + QUIET_MS)
    expect(handlers.onPlaybackIdle).not.toHaveBeenCalled()
    heard(0, 1101 + QUIET_MS)
    heard(0, 5000)
    expect(handlers.onPlaybackIdle).toHaveBeenCalledTimes(1)
  })

  it('keeps the turn across a pause inside a sentence', () => {
    const { handlers, heard } = setup()
    heard(0.4, 0)
    heard(0, QUIET_MS - 100)
    heard(0.4, QUIET_MS)
    heard(0, QUIET_MS + 400)
    expect(handlers.onPlaybackIdle).not.toHaveBeenCalled()
    expect(handlers.onAudioOut).toHaveBeenCalledTimes(2)
  })
})
