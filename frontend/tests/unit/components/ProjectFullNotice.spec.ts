import { beforeEach, describe, expect, it } from 'vitest'
import { mount, RouterLinkStub } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createI18n } from 'vue-i18n'
import ProjectFullNotice from '@/components/projects/ProjectFullNotice.vue'
import { useChatsStore } from '@/stores/chats'
import { useProjectChatsStore } from '@/stores/projectChats'
import type { ProjectChatItem } from '@/services/api/projectsApi'
import en from '@/i18n/locales/en/chat.json'
import de from '@/i18n/locales/de/chat.json'

function mountNotice(locale: 'en' | 'de') {
  const i18n = createI18n({ legacy: false, locale, messages: { en, de } })

  return mount(ProjectFullNotice, {
    global: { plugins: [i18n], stubs: { Icon: true, RouterLink: RouterLinkStub } },
  })
}

function openChatInProject(chatId: number, projectId: string) {
  useChatsStore().activeChatId = chatId
  useProjectChatsStore().set(projectId, [{ id: chatId } as ProjectChatItem])
}

describe('ProjectFullNotice', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
  })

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

  it('leads to the files of the project the open chat is in', () => {
    openChatInProject(31, 'b1cc6fb1')

    const link = mountNotice('en').getComponent(RouterLinkStub)

    expect(link.attributes('data-testid')).toBe('link-project-full-files')
    expect(link.text()).toBe('Open project files')
    expect(link.props('to')).toEqual({
      name: 'project',
      params: { id: 'b1cc6fb1' },
      query: { tab: 'files' },
    })
  })

  it('names the link in the language of the person', () => {
    openChatInProject(31, 'b1cc6fb1')

    expect(mountNotice('de').getComponent(RouterLinkStub).text()).toBe('Projektdateien öffnen')
  })

  it('offers no link when the open chat is in no project', () => {
    useChatsStore().activeChatId = 31
    useProjectChatsStore().set('b1cc6fb1', [{ id: 99 } as ProjectChatItem])

    expect(mountNotice('en').findComponent(RouterLinkStub).exists()).toBe(false)
  })
})
