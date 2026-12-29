import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { ref } from 'vue'

const phone = ref(true)

vi.mock('@/composables/usePhoneChrome', () => ({
  usePhoneChrome: () => ({ isPhoneChrome: phone }),
}))

import ChatProjectPicker from '@/components/projects/ChatProjectPicker.vue'
import { useProjectsStore } from '@/stores/projects'
import { englishI18n } from './fixtures'

/** What the list of the chat's projects says to a person who has none. */
async function emptyText(): Promise<string> {
  const store = useProjectsStore()
  vi.spyOn(store, 'loadOnce').mockResolvedValue(undefined)
  store.loaded = true
  const wrapper = mount(ChatProjectPicker, {
    props: { enabled: true },
    global: { plugins: [englishI18n()], stubs: { Teleport: true, RouterLink: true } },
  })
  await (wrapper.vm as unknown as { openAt: (at: DOMRect) => Promise<void> }).openAt(new DOMRect())
  await flushPromises()
  const text = wrapper.get('[data-testid="text-chat-project-empty"]').text()
  wrapper.unmount()
  return text
}

describe('the project list of a chat while there is no project', () => {
  beforeEach(() => setActivePinia(createPinia()))
  afterEach(() => vi.restoreAllMocks())

  it('points to the menu on a phone and to the sidebar on a computer', async () => {
    phone.value = true
    expect(await emptyText()).toBe(
      'You have no projects yet. Open the menu at the top left and press + next to Projects.'
    )

    phone.value = false
    expect(await emptyText()).toBe('You have no projects yet. Create one in the Chats panel.')
  })
})
