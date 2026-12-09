import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick, reactive } from 'vue'
import type { Message } from '@/stores/history'

vi.mock('@/services/api/mediaAuth', () => ({
  authenticatedMediaSrc: (url: string) => `https://api.example.test${url}`,
  ensureMediaCredential: vi.fn(async () => {}),
}))

import { createArtifactShownTracker, watchArtifactShown } from '@/services/liveVoice/artifactShown'
import { clearLiveAnswers, liveAnswerIds } from '@/services/liveVoice/answers'

const flush = async () => {
  for (let i = 0; i < 5; i++) await nextTick()
}

const row = (): Message =>
  reactive({
    id: 'm1',
    role: 'assistant',
    parts: [{ type: 'text', content: '' }],
    timestamp: new Date(),
  }) as Message

describe('watchArtifactShown', () => {
  const images: Array<{ src: string; onload: (() => void) | null }> = []

  beforeEach(() => {
    images.length = 0
    vi.stubGlobal(
      'Image',
      class {
        src = ''
        onload: (() => void) | null = null
        onerror: (() => void) | null = null
        constructor() {
          images.push(this)
        }
      }
    )
  })

  afterEach(() => vi.unstubAllGlobals())

  it('reports a picture only after it has loaded', async () => {
    const message = row()
    const report = vi.fn()
    watchArtifactShown(() => message, report)
    await flush()
    expect(report).not.toHaveBeenCalled()

    message.parts.push({ type: 'image', url: '/up/fox.png' })
    await flush()
    expect(images[0].src).toBe('https://api.example.test/up/fox.png')
    expect(report).not.toHaveBeenCalled()

    images[0].onload?.()
    await flush()
    expect(report).toHaveBeenCalledOnce()
  })

  it('reports a video as soon as it is in the message', async () => {
    const message = row()
    const report = vi.fn()
    watchArtifactShown(() => message, report)

    message.parts.push({ type: 'video', url: '/up/fox.mp4' })
    await flush()

    expect(report).toHaveBeenCalledOnce()
  })

  it('says nothing once the call stopped waiting', async () => {
    const message = row()
    const report = vi.fn()
    const stop = watchArtifactShown(() => message, report)

    message.parts.push({ type: 'image', url: '/up/fox.png' })
    await flush()
    stop()
    images[0].onload?.()
    await flush()

    expect(report).not.toHaveBeenCalled()
  })
})

describe('createArtifactShownTracker', () => {
  beforeEach(() => clearLiveAnswers())

  it('puts the row of a finished document on the call screen', () => {
    const tracker = createArtifactShownTracker({ messages: [] }, () => null)

    tracker.track({ state: 'completed', messageId: 55 }, 'row-1')

    expect(liveAnswerIds.value.has('row-1')).toBe(true)
    tracker.stop()
  })

  it('marks nothing when no row was added', () => {
    const tracker = createArtifactShownTracker({ messages: [] }, () => null)

    tracker.track({ state: 'completed', messageId: 55 }, null)

    expect(liveAnswerIds.value.size).toBe(0)
    tracker.stop()
  })
})
