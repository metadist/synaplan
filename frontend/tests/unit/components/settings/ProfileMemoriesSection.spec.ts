import { describe, expect, it } from 'vitest'
import { ref } from 'vue'
import { mount } from '@vue/test-utils'
import ProfileMemoriesSection from '@/components/settings/ProfileMemoriesSection.vue'
import { profileSettingsKey, type ProfileSettings } from '@/composables/useProfileSettings'
import { mockProfile } from '@/mocks/profile'
import type { UserProfile } from '@/mocks/profile'

function mountSection(memoriesEnabled: boolean) {
  const formData = ref<UserProfile>({ ...mockProfile, memoriesEnabled })
  const wrapper = mount(ProfileMemoriesSection, {
    attachTo: document.body,
    global: {
      stubs: { Icon: true },
      provide: {
        [profileSettingsKey as symbol]: {
          formData,
          profileLoaded: ref(true),
          shouldHighlight: ref(false),
        } as ProfileSettings,
      },
    },
  })
  return { wrapper, formData }
}

describe('ProfileMemoriesSection', () => {
  it('names the switch and describes what it does', () => {
    const { wrapper } = mountSection(true)
    const input = wrapper.get('[data-testid="toggle-memories-enabled"] input')
      .element as HTMLInputElement

    expect(input.getAttribute('role')).toBe('switch')
    const title = document.getElementById(input.getAttribute('aria-labelledby') ?? '')
    expect(title?.textContent?.trim()).toBe('Enable memories and long-term memory')

    const hint = document.getElementById(input.getAttribute('aria-describedby') ?? '')
    expect(hint?.textContent).toContain('On. The AI can use your memories')
  })

  it('turns memories off in the form and says what that means', async () => {
    const { wrapper, formData } = mountSection(true)
    const input = wrapper.get('[data-testid="toggle-memories-enabled"] input')

    await input.setValue(false)

    expect(formData.value.memoriesEnabled).toBe(false)
    const hint = document.getElementById(input.attributes('aria-describedby') ?? '')
    expect(hint?.textContent).toContain('Off. The AI stops using your memories')
  })
})
