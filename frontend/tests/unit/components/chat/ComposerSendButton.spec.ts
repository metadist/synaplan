import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import ComposerSendButton from '@/components/chat/ComposerSendButton.vue'
import chat from '@/i18n/locales/en/chat.json'

function mountButton(props: { stop: boolean; stopping?: boolean; disabled?: boolean }) {
  return mount(ComposerSendButton, {
    props,
    global: {
      plugins: [createI18n({ legacy: false, locale: 'en', messages: { en: chat } })],
    },
  })
}

describe('ComposerSendButton', () => {
  it('sends while nothing is underway', async () => {
    const wrapper = mountButton({ stop: false })
    const button = wrapper.get('[data-testid="btn-chat-send"]')
    expect(button.attributes('aria-label')).toBe('Send message')
    expect(button.attributes('disabled')).toBeUndefined()

    await button.trigger('click')
    expect(wrapper.emitted('click')).toHaveLength(1)
  })

  it('stops an answer that is underway', () => {
    const button = mountButton({ stop: true }).get('[data-testid="btn-chat-send"]')
    expect(button.attributes('aria-label')).toBe('Stop')
    expect(button.attributes('disabled')).toBeUndefined()
    expect(button.attributes('data-stopping')).toBeUndefined()
  })

  it('says at once that it stops and takes no second click', async () => {
    const wrapper = mountButton({ stop: true, stopping: true })
    const button = wrapper.get('[data-testid="btn-chat-send"]')
    expect(button.attributes('aria-label')).toBe('Stopping…')
    expect(button.attributes('aria-busy')).toBe('true')
    expect(button.attributes('data-stopping')).toBe('true')
    expect(button.attributes('disabled')).toBeDefined()

    await button.trigger('click')
    expect(wrapper.emitted('click')).toBeUndefined()
  })

  it('is Send again once the answer ended, whatever the stop said', () => {
    const button = mountButton({ stop: false, stopping: true }).get('[data-testid="btn-chat-send"]')
    expect(button.attributes('aria-label')).toBe('Send message')
    expect(button.attributes('disabled')).toBeUndefined()
  })
})
