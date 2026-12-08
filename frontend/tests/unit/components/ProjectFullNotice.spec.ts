import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import ProjectFullNotice from '@/components/projects/ProjectFullNotice.vue'
import en from '@/i18n/locales/en/chat.json'
import de from '@/i18n/locales/de/chat.json'

function mountNotice(locale: 'en' | 'de') {
  const i18n = createI18n({ legacy: false, locale, messages: { en, de } })

  return mount(ProjectFullNotice, { global: { plugins: [i18n], stubs: { Icon: true } } })
}

describe('ProjectFullNotice', () => {
  it('says that the project is full and that the file stays in the chat', () => {
    const notice = mountNotice('en').get('[data-testid="project-full-notice"]')

    expect(notice.text()).toContain('This project is full')
    expect(notice.text()).toContain('stays in this chat')
    expect(notice.attributes('role')).toBe('status')
  })

  it('says it in the language of the person', () => {
    expect(mountNotice('de').get('[data-testid="project-full-notice"]').text()).toContain(
      'Dieses Projekt ist voll'
    )
  })
})
