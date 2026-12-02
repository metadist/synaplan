import { beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, nextTick, ref } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import { useLiveStageChat } from '@/composables/useLiveStageChat'
import { useHistoryStore } from '@/stores/history'
import type { LiveStageMediaItem } from '@/utils/liveStageMedia'

vi.mock('@/services/api', () => ({ chatApi: {} }))

vi.mock('@/services/authService', () => ({
  authService: { isAuthenticated: () => true },
}))

describe('useLiveStageChat', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
  })

  const setup = () => {
    const store = useHistoryStore()
    store.addMessage('assistant', [{ type: 'text', content: 'From yesterday' }])
    const live = ref(false)
    const media = ref<LiveStageMediaItem[]>([])
    const onShown = vi.fn()
    const { shown: chat, answerId } = useLiveStageChat(
      () => live.value,
      computed(() => media.value),
      onShown
    )
    return { store, live, media, onShown, chat, answerId }
  }

  it('keeps the chat away until this conversation has its first answer', async () => {
    const { store, live, onShown, chat } = setup()

    live.value = true
    await nextTick()
    store.addMessage('user', [{ type: 'text', content: 'Hello' }])
    expect(chat.value).toBe(false)

    store.addMessage('assistant', [{ type: 'text', content: 'Hi there' }])
    await nextTick()

    expect(chat.value).toBe(true)
    expect(onShown).toHaveBeenCalledTimes(1)
  })

  it('gives way to a picture on the stage and comes back after it', async () => {
    const { store, live, media, onShown, chat } = setup()
    live.value = true
    await nextTick()
    store.addMessage('assistant', [{ type: 'text', content: 'Hi there' }])
    await nextTick()

    media.value = [{ id: 'a', type: 'image', url: '/fox.png' }]
    await nextTick()
    expect(chat.value).toBe(false)

    media.value = []
    await nextTick()
    expect(chat.value).toBe(true)
    expect(onShown).toHaveBeenCalledTimes(2)
  })

  it('is off outside a live conversation', async () => {
    const { store, live, chat } = setup()
    live.value = true
    await nextTick()
    store.addMessage('assistant', [{ type: 'text', content: 'Hi there' }])
    await nextTick()

    live.value = false
    await nextTick()

    expect(chat.value).toBe(false)
  })

  it('names only the latest answer of this conversation', async () => {
    const { store, live, media, answerId } = setup()
    expect(answerId.value).toBeNull()

    live.value = true
    await nextTick()
    store.addMessage('user', [{ type: 'text', content: 'Hello' }])
    expect(answerId.value).toBeNull()

    store.addMessage('assistant', [{ type: 'text', content: 'Hi there' }])
    const first = store.messages.at(-1)?.id
    expect(answerId.value).toBe(first)

    store.addMessage('user', [{ type: 'text', content: 'And tomorrow?' }])
    expect(answerId.value).toBe(first)

    store.addMessage('assistant', [{ type: 'text', content: 'Sunny.' }])
    expect(answerId.value).toBe(store.messages.at(-1)?.id)
    expect(answerId.value).not.toBe(first)

    media.value = [{ id: 'm1', type: 'image', url: '/up/a.png' }]
    expect(answerId.value).toBeNull()
  })
})
