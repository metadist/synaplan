import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'

const reloadMedia = vi.fn(async () => {})

vi.mock('@/services/api/mediaAuth', () => ({
  useMediaSrc: () => ({
    mediaSrc: (url: string) => `https://api.example.test${url}?media_token=t`,
    reloadMedia,
  }),
}))

import LiveVoiceMedia from '@/components/chat/LiveVoiceMedia.vue'

const i18n = createI18n({ legacy: false, locale: 'en', missingWarn: false, fallbackWarn: false })

const mountMedia = () =>
  mount(LiveVoiceMedia, {
    props: {
      items: [
        { id: 'a', type: 'image', url: '/up/fox.png' },
        { id: 'b', type: 'video', url: '/up/fox.mp4', poster: '/up/fox.jpg' },
      ],
    },
    global: { plugins: [i18n] },
  })

describe('LiveVoiceMedia in the app', () => {
  it('loads pictures and videos from the server with a media credential', () => {
    const wrapper = mountMedia()

    expect(wrapper.get('[data-testid="img-live-voice-media"]').attributes('src')).toBe(
      'https://api.example.test/up/fox.png?media_token=t'
    )
    const video = wrapper.get('[data-testid="video-live-voice-media"]')
    expect(video.attributes('src')).toBe('https://api.example.test/up/fox.mp4?media_token=t')
    expect(video.attributes('poster')).toBe('https://api.example.test/up/fox.jpg?media_token=t')
  })

  it('renews the credential once when a picture is rejected', async () => {
    const wrapper = mountMedia()
    const picture = wrapper.get('[data-testid="img-live-voice-media"]')

    await picture.trigger('error')
    await picture.trigger('error')

    expect(reloadMedia).toHaveBeenCalledTimes(1)
  })

  it('shows a placeholder with a status for a picture that is still being made', () => {
    const wrapper = mount(LiveVoiceMedia, {
      props: { items: [{ id: 'a:pending', type: 'image', url: '', pending: true }] },
      global: { plugins: [i18n] },
    })

    const pending = wrapper.get('[data-testid="pending-live-voice-media-image"]')
    expect(pending.attributes('role')).toBe('status')
    expect(pending.text()).toContain('message.mediaJob.title.image')
    expect(wrapper.find('[data-testid="img-live-voice-media"]').exists()).toBe(false)
  })
})
