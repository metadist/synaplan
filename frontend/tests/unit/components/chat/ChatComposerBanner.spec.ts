import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { reactive } from 'vue'
import { createI18n } from 'vue-i18n'
import ChatComposerBanner from '@/components/chat/ChatComposerBanner.vue'
import chat from '@/i18n/locales/en/chat.json'
import assistants from '@/i18n/locales/en/assistants.json'

const incognito = reactive({
  active: false,
  useSavedContext: true,
  setUseSavedContext: vi.fn(),
})
const history = reactive({ messages: [] as unknown[] })

vi.mock('@/stores/incognito', () => ({ useIncognitoStore: () => incognito }))
vi.mock('@/stores/history', () => ({ useHistoryStore: () => history }))
vi.mock('@/stores/guest', () => ({
  useGuestStore: () => ({
    shouldShowBanner: true,
    remainingMessages: 3,
    maxMessages: 5,
    dismissBanner: vi.fn(),
  }),
}))

function mountBanner(props: Partial<InstanceType<typeof ChatComposerBanner>['$props']> = {}) {
  return mount(ChatComposerBanner, {
    props: { showPendingPurchase: false, isGuestMode: false, pinnedAssistantName: null, ...props },
    global: {
      plugins: [
        createI18n({ legacy: false, locale: 'en', messages: { en: { ...chat, ...assistants } } }),
      ],
      stubs: { GuestBanner: true, PendingPurchaseBanner: true, Icon: true },
    },
  })
}

describe('ChatComposerBanner', () => {
  beforeEach(() => {
    incognito.active = false
    incognito.useSavedContext = true
    incognito.setUseSavedContext.mockClear()
    history.messages = []
  })

  it('shows nothing for a plain signed-in chat', () => {
    expect(mountBanner().html()).not.toContain('data-testid')
  })

  it('lets an empty incognito chat switch saved context off', async () => {
    incognito.active = true
    const wrapper = mountBanner()
    const box = wrapper.get('[data-testid="check-incognito-saved-context"]')
    ;(box.element as HTMLInputElement).checked = false
    await box.trigger('change')
    expect(incognito.setUseSavedContext).toHaveBeenCalledWith(false)
  })

  it('locks the saved-context choice once the incognito chat has a message', () => {
    incognito.active = true
    history.messages = [{}]
    const wrapper = mountBanner()
    expect(wrapper.find('[data-testid="check-incognito-saved-context"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="text-incognito-saved-context"]').exists()).toBe(true)
  })

  it('names the pinned assistant and asks to go back to the default model', async () => {
    const wrapper = mountBanner({ pinnedAssistantName: 'Tax helper' })
    expect(wrapper.get('[data-testid="banner-pinned-assistant"]').text()).toContain('Tax helper')
    await wrapper.get('[data-testid="btn-pinned-assistant-stop"]').trigger('click')
    expect(wrapper.emitted('stop-pinned-assistant')).toHaveLength(1)
  })

  it('puts a waiting store purchase ahead of the guest banner', () => {
    const wrapper = mountBanner({ showPendingPurchase: true, isGuestMode: true })
    expect(wrapper.findComponent({ name: 'PendingPurchaseBanner' }).exists()).toBe(true)
    expect(wrapper.findComponent({ name: 'GuestBanner' }).exists()).toBe(false)
  })
})
