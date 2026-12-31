import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, defineStore, setActivePinia } from 'pinia'
import { computed, defineComponent, ref } from 'vue'

/** The next chat the list offers, and the empty one New chat would open. */
let next: number | null = 4
const EMPTY = 31
const MADE = 32

vi.mock('@/stores/chats', () => {
  const useChatsStore = defineStore('chats', () => {
    const activeChatId = ref<number | null>(9)
    async function releaseUnavailableChat(chatId: number) {
      if (activeChatId.value === chatId) activeChatId.value = null
      await new Promise((resolve) => setTimeout(resolve))
      if (activeChatId.value === null) activeChatId.value = next
    }
    async function findOrCreateEmptyChat() {
      activeChatId.value = EMPTY
    }
    async function createChat() {
      activeChatId.value = MADE
    }
    return { activeChatId, releaseUnavailableChat, findOrCreateEmptyChat, createChat }
  })
  return { useChatsStore }
})

const { useChatsStore } = await import('@/stores/chats')
const { useComposerDrafts } = await import('@/composables/useComposerDrafts')
const { useInputPersistence } = await import('@/composables/useInputPersistence')
const { useKeepUnsentText } = await import('@/composables/useKeepUnsentText')

const Page = defineComponent({
  setup() {
    const text = ref('')
    const chats = useChatsStore()
    useKeepUnsentText()
    useComposerDrafts(
      { text, files: ref([]), pastedBlocks: ref([]) },
      { chatId: computed(() => chats.activeChatId), disabled: ref(false), held: ref(false) }
    )
    return { text }
  },
  template: '<textarea v-model="text" />',
})

describe('what stands unsent in a chat that is taken away', () => {
  let page: VueWrapper
  const field = () => page.get('textarea').element.value
  const drafts = () => useInputPersistence('chat')

  async function takeAway(chatId: number): Promise<void> {
    await (
      useChatsStore() as unknown as { releaseUnavailableChat: (id: number) => Promise<void> }
    ).releaseUnavailableChat(chatId)
    await flushPromises()
  }

  beforeEach(() => {
    localStorage.clear()
    setActivePinia(createPinia())
    next = 4
    page = mount(Page)
  })

  it('goes to the chat that opens in its place', async () => {
    await page.get('textarea').setValue('Half a sentence')
    await takeAway(9)
    expect(useChatsStore().activeChatId).toBe(4)
    expect(field()).toBe('Half a sentence')
    expect(drafts().loadInput(9)).toBeFalsy()
  })

  it.each([
    ['that one has a draft of its own', 4],
    ['there is none', null],
  ])('goes to a new chat when %s', async (_name, other) => {
    next = other
    if (other !== null) drafts().saveInput('Already here', other)
    await page.get('textarea').setValue('Half a sentence')
    await takeAway(9)
    expect(useChatsStore().activeChatId).toBe(EMPTY)
    expect(field()).toBe('Half a sentence')
    if (other !== null) expect(drafts().loadInput(other)).toBe('Already here')
  })

  it('goes to one more chat when the empty one holds unsent text as well', async () => {
    next = EMPTY
    drafts().saveInput('Already here', EMPTY)
    await page.get('textarea').setValue('Half a sentence')
    await takeAway(9)
    expect(useChatsStore().activeChatId).toBe(MADE)
    expect(field()).toBe('Half a sentence')
    expect(drafts().loadInput(EMPTY)).toBe('Already here')
  })

  it('opens no new chat when nothing was typed, or another chat went away', async () => {
    await takeAway(9)
    expect(useChatsStore().activeChatId).toBe(4)
    await page.get('textarea').setValue('Mine')
    await takeAway(77)
    expect(useChatsStore().activeChatId).toBe(4)
    expect(field()).toBe('Mine')
  })
})
