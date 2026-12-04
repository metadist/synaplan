import { beforeEach, describe, expect, it } from 'vitest'
import { nextTick, ref } from 'vue'
import { useLivePlaybackHold } from '@/composables/useLivePlaybackHold'
import { dropStoppedMedia, mediaStarted, mediaStopped } from '@/services/liveVoice/playbackHold'

function setup(options: { live?: boolean; muted?: boolean; mayUnmute?: boolean } = {}) {
  const live = ref(options.live ?? true)
  const muted = ref(options.muted ?? false)
  const may = ref(options.mayUnmute ?? true)
  const toggle = () => {
    muted.value = !muted.value
  }
  useLivePlaybackHold(live, muted, toggle, () => may.value)
  return { live, muted, may, toggle }
}

describe('useLivePlaybackHold', () => {
  const player = {} as EventTarget

  beforeEach(async () => {
    mediaStopped(player)
    dropStoppedMedia()
    await nextTick()
  })

  it('mutes the call while something plays and opens the microphone again after', async () => {
    const { muted } = setup()

    mediaStarted(player)
    await nextTick()
    expect(muted.value).toBe(true)

    mediaStopped(player)
    await nextTick()
    expect(muted.value).toBe(false)
  })

  it('leaves a mute the person set before the playback', async () => {
    const { muted } = setup({ muted: true })

    mediaStarted(player)
    await nextTick()
    mediaStopped(player)
    await nextTick()

    expect(muted.value).toBe(true)
  })

  it('does not mute again after the person unmuted during the playback', async () => {
    const { muted, toggle } = setup()

    mediaStarted(player)
    await nextTick()
    toggle()
    await nextTick()
    expect(muted.value).toBe(false)

    mediaStopped(player)
    await nextTick()
    expect(muted.value).toBe(false)
  })

  it('keeps the mute the person set again during the playback', async () => {
    const { muted, toggle } = setup()

    mediaStarted(player)
    await nextTick()
    toggle()
    await nextTick()
    toggle()
    await nextTick()

    mediaStopped(player)
    await nextTick()
    expect(muted.value).toBe(true)
  })

  it('does nothing without a call', async () => {
    const { muted } = setup({ live: false })

    mediaStarted(player)
    await nextTick()

    expect(muted.value).toBe(false)
  })

  it('stays muted when the call itself keeps the microphone closed', async () => {
    const { muted, may } = setup()

    mediaStarted(player)
    await nextTick()
    may.value = false
    mediaStopped(player)
    await nextTick()

    expect(muted.value).toBe(true)
  })
})
