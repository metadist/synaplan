import { defineComponent } from 'vue'
import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import { isAccountPanelPath, useNavSections } from '@/composables/useNavSections'
import { useAuthStore, type User } from '@/stores/auth'
import { useChatsStore } from '@/stores/chats'

function mountSections(user: { email: string; level: string } | null) {
  setActivePinia(createPinia())
  const auth = useAuthStore()
  auth.user = user
    ? ({
        id: 1,
        email: user.email,
        level: user.level,
        isAdmin: user.level === 'ADMIN',
      } as User)
    : null

  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:pathMatch(.*)*', component: { template: '<div />' } }],
  })

  const Harness = defineComponent({
    setup() {
      return useNavSections()
    },
    template: '<div />',
  })

  return mount(Harness, { global: { plugins: [router] } })
}

describe('useNavSections', () => {
  it('gives guests only Chats', () => {
    const wrapper = mountSections(null)
    const keys = wrapper.vm.sections.map((section: { key: string }) => section.key)
    expect(keys).toEqual(['chats'])
  })

  it('splits signed-in navigation into Chats, Library, Agents and Channels', () => {
    const wrapper = mountSections({ email: 'user@test.com', level: 'PRO' })
    const keys = wrapper.vm.sections.map((section: { key: string }) => section.key)
    expect(keys).toEqual(['chats', 'library', 'assistants', 'channels'])
  })

  it('adds Operate for admins', () => {
    const wrapper = mountSections({ email: 'admin@test.com', level: 'ADMIN' })
    const keys = wrapper.vm.sections.map((section: { key: string }) => section.key)
    expect(keys).toContain('operate')
  })

  it('does not treat /channels as a chat route', () => {
    const wrapper = mountSections({ email: 'user@test.com', level: 'PRO' })
    expect(wrapper.vm.sectionKeyForPath('/')).toBe('chats')
    expect(wrapper.vm.sectionKeyForPath('/chats/incoming')).toBe('chats')
    expect(wrapper.vm.sectionKeyForPath('/files/search')).toBe('library')
    expect(wrapper.vm.sectionKeyForPath('/channels')).toBe('channels')
    expect(wrapper.vm.sectionKeyForPath('/channels/widgets')).toBe('channels')
    expect(wrapper.vm.sectionKeyForPath('/ai/models')).toBe('assistants')
    expect(wrapper.vm.sectionKeyForPath('/ai/routing')).toBe('assistants')
    expect(wrapper.vm.sectionKeyForPath('/ai/agents')).toBe('assistants')
    expect(wrapper.vm.sectionKeyForPath('/ai/agents/4')).toBe('assistants')
    expect(wrapper.vm.sectionKeyForPath('/ai/instructions')).toBe('assistants')
    expect(wrapper.vm.sectionKeyForPath('/channels/tasks')).toBe('assistants')
    expect(wrapper.vm.sectionKeyForPath('/channels/approvals')).toBe('assistants')
    expect(wrapper.vm.sectionKeyForPath('/admin/people')).toBe('operate')
    expect(wrapper.vm.sectionKeyForPath('/admin/plugins/synascriber')).toBe('operate')
    expect(wrapper.vm.sectionKeyForPath('/plugins/synascriber')).toBe('channels')
    expect(wrapper.vm.sectionKeyForPath('/profile')).toBeNull()
  })

  it('files the partner pages: the registry under Admin, the role pages under the account', () => {
    const wrapper = mountSections({ email: 'admin@test.com', level: 'ADMIN' })

    expect(wrapper.vm.sectionKeyForPath('/admin/sales-partners')).toBe('operate')
    expect(wrapper.vm.sectionKeyForPath('/distributor')).toBeNull()
    expect(wrapper.vm.sectionKeyForPath('/partner/customers')).toBeNull()
    expect(isAccountPanelPath('/distributor')).toBe(true)
    expect(isAccountPanelPath('/partner/customers')).toBe(true)
    expect(isAccountPanelPath('/admin/sales-partners')).toBe(false)
  })

  it('opens an Admin page from the Admin icon even after the meeting-notes plugin page', async () => {
    localStorage.clear()
    localStorage.setItem('synaplan.nav.lastOperate', '/plugins/synascriber')
    const wrapper = mountSections({ email: 'admin@test.com', level: 'ADMIN' })
    await wrapper.vm.$router.push('/')
    await wrapper.vm.selectSection('operate')
    await flushPromises()
    expect(wrapper.vm.$router.currentRoute.value.path).toBe('/admin')
  })

  it('ends the Agents panel with AI settings in a Settings group, and its rail button opens an agent page', async () => {
    localStorage.clear()
    const onSettings = mountSections({ email: 'user@test.com', level: 'PRO' })
    await onSettings.vm.$router.push('/ai/models')
    const groups = onSettings.vm.activeGroups as Array<{
      key: string | null
      items: Array<{ key: string }>
    }>
    expect(groups[0]?.key).toBe('assistants')
    expect(groups.at(-1)?.key).toBe('settings')
    expect(groups.at(-1)?.items.map((item) => item.key)).toEqual(['ai-models'])

    localStorage.clear()
    const fromChat = mountSections({ email: 'user@test.com', level: 'PRO' })
    await fromChat.vm.$router.push('/')
    await fromChat.vm.selectSection('assistants')
    await flushPromises()
    expect(['/ai/agents', '/prompts']).toContain(fromChat.vm.$router.currentRoute.value.path)
  })

  it('puts the apps under Apps and tasks, approvals and shortcuts under Agents', () => {
    const wrapper = mountSections({ email: 'user@test.com', level: 'PRO' })
    expect(wrapper.vm.sectionKeyForPath('/apps')).toBe('channels')
    expect(wrapper.vm.sectionKeyForPath('/apps/connected')).toBe('channels')
    expect(wrapper.vm.sectionKeyForPath('/apps/telegram')).toBe('channels')
    expect(wrapper.vm.sectionKeyForPath('/plugins/fastbill')).toBe('channels')
    expect(wrapper.vm.sectionKeyForPath('/tasks')).toBe('assistants')
    expect(wrapper.vm.sectionKeyForPath('/approvals')).toBe('assistants')
    expect(wrapper.vm.sectionKeyForPath('/prompts')).toBe('assistants')
    expect(wrapper.vm.sectionKeyForPath('/skills')).toBe('assistants')
  })

  it('selects no rail section on profile pages and remembers the previous one', async () => {
    const wrapper = mountSections({ email: 'user@test.com', level: 'PRO' })
    const router = wrapper.vm.$router

    await router.push('/files')
    await router.isReady()
    expect(wrapper.vm.activeKey).toBe('library')

    await router.push('/settings/profile')
    await router.isReady()
    expect(wrapper.vm.activeKey).toBeNull()

    await router.push('/memories')
    await router.isReady()
    expect(wrapper.vm.activeKey).toBeNull()

    await router.push('/not-a-section')
    await router.isReady()
    expect(wrapper.vm.activeKey).toBe('library')
  })

  it('returns to the last thread when Chats is chosen from another page', async () => {
    const wrapper = mountSections({ email: 'user@test.com', level: 'PRO' })
    const findOrCreate = vi.spyOn(useChatsStore(), 'findOrCreateEmptyChat').mockResolvedValue(null)
    const router = wrapper.vm.$router

    await router.push('/files')
    await router.isReady()
    await wrapper.vm.selectSection('chats')
    await router.isReady()

    expect(findOrCreate).not.toHaveBeenCalled()
    expect(router.currentRoute.value.path).toBe('/')
  })

  it('keeps the open conversation when Chats is clicked on the chat page', async () => {
    const wrapper = mountSections({ email: 'user@test.com', level: 'PRO' })
    const findOrCreate = vi.spyOn(useChatsStore(), 'findOrCreateEmptyChat').mockResolvedValue(null)
    const router = wrapper.vm.$router

    await router.push('/')
    await router.isReady()
    await wrapper.vm.selectSection('chats')

    expect(findOrCreate).not.toHaveBeenCalled()
    expect(router.currentRoute.value.path).toBe('/')
  })

  it('sends a guest to the chat page without creating a chat', async () => {
    const wrapper = mountSections(null)
    const findOrCreate = vi.spyOn(useChatsStore(), 'findOrCreateEmptyChat').mockResolvedValue(null)
    const router = wrapper.vm.$router

    await router.push('/files')
    await router.isReady()
    await wrapper.vm.selectSection('chats')
    await router.isReady()

    expect(findOrCreate).not.toHaveBeenCalled()
    expect(router.currentRoute.value.path).toBe('/')
  })
})
