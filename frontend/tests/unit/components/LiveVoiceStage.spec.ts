import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import LiveVoiceStage from '@/components/chat/LiveVoiceStage.vue'
import type { LiveStageMediaItem } from '@/utils/liveStageMedia'

const i18n = createI18n({ legacy: false, locale: 'en', missingWarn: false, fallbackWarn: false })

const mountStage = (media?: LiveStageMediaItem[], chat = false) =>
  mount(LiveVoiceStage, {
    props: {
      phase: 'listening',
      status: 'Listening',
      statusHint: '',
      micLevel: 0,
      outLevel: 0,
      muted: false,
      media,
      chat,
    },
    global: { plugins: [i18n], stubs: { LiveVoiceOrb: true } },
  })

describe('LiveVoiceStage media', () => {
  it('keeps the circle in the middle while nothing was made', () => {
    const wrapper = mountStage()

    expect(wrapper.find('[data-testid="list-live-voice-media"]').exists()).toBe(false)
    expect(wrapper.classes()).not.toContain('live-voice-stage--raised')
  })

  it('raises the circle and shows a made picture', () => {
    const wrapper = mountStage([{ id: 'a', type: 'image', url: '/fox.png', alt: 'A fox' }])

    expect(wrapper.classes()).toContain('live-voice-stage--raised')
    const picture = wrapper.get('[data-testid="img-live-voice-media"]')
    expect(picture.attributes('src')).toBe('/fox.png')
    expect(picture.attributes('alt')).toBe('A fox')
  })

  it('lists several pictures and videos side by side', () => {
    const wrapper = mountStage([
      { id: 'a', type: 'image', url: '/fox.png' },
      { id: 'b', type: 'video', url: '/fox.mp4', poster: '/fox.jpg' },
    ])

    expect(wrapper.findAll('[data-testid="item-live-voice-media"]')).toHaveLength(2)
    const video = wrapper.get('[data-testid="video-live-voice-media"]')
    expect(video.attributes('poster')).toBe('/fox.jpg')
    expect(video.attributes('autoplay')).toBeUndefined()
    expect(wrapper.get('[data-testid="list-live-voice-media"]').classes()).not.toContain(
      'live-voice-media--single'
    )
  })

  it('raises the circle and leaves the space under it to the chat', () => {
    const wrapper = mountStage(undefined, true)

    expect(wrapper.classes()).toContain('live-voice-stage--raised')
    expect(wrapper.classes()).toContain('live-voice-stage--chat')
    expect(wrapper.find('[data-testid="list-live-voice-media"]').exists()).toBe(false)
  })
})
