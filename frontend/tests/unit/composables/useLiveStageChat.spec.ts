import { beforeEach, describe, expect, it, vi } from 'vitest'
import { computed, nextTick, ref } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import { useLiveStageChat } from '@/composables/useLiveStageChat'
import { useHistoryStore } from '@/stores/history'
import { noteLiveAnswer, noteLiveTyped } from '@/services/liveVoice/answers'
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
    const {
      shown: chat,
      answerId,
      rows,
    } = useLiveStageChat(
      () => live.value,
      computed(() => media.value),
      onShown
    )
    /** An answer from Synaplan, as the live conversation marks it. */
    const answer = (content: string) => {
      store.addMessage('assistant', [{ type: 'text', content }])
      const id = store.messages.at(-1)?.id ?? ''
      noteLiveAnswer(id)
      return id
    }
    /** A message the person typed into the call. */
    const typed = (content: string) => {
      store.addMessage('user', [{ type: 'text', content }])
      const id = store.messages.at(-1)?.id ?? ''
      noteLiveTyped(id)
      return id
    }
    return { store, live, media, onShown, chat, answerId, rows, answer, typed }
  }

  it('keeps the chat away until Synaplan has answered in this conversation', async () => {
    const { store, live, onShown, chat, answer } = setup()

    live.value = true
    await nextTick()
    store.addMessage('user', [{ type: 'text', content: 'Hello' }])
    store.addMessage('assistant', [{ type: 'text', content: 'Hi there' }])
    await nextTick()
    expect(chat.value).toBe(false)
    expect(onShown).not.toHaveBeenCalled()

    answer('Berlin has 3.7 million people.')
    await nextTick()

    expect(chat.value).toBe(true)
    expect(onShown).toHaveBeenCalledTimes(1)
  })

  it('shows a typed message at once, then with its answer, until a newer answer comes', async () => {
    const { live, onShown, chat, rows, answer, typed } = setup()
    live.value = true
    await nextTick()

    const question = typed('What is in my notes?')
    await nextTick()
    expect(chat.value).toBe(true)
    expect(onShown).toHaveBeenCalledTimes(1)
    expect([...(rows.value ?? [])]).toEqual([question])

    const reply = answer('Three entries about the kitchen.')
    await nextTick()
    expect([...(rows.value ?? [])].sort()).toEqual([question, reply].sort())

    const spoken = answer('The answer to something said aloud.')
    await nextTick()
    expect([...(rows.value ?? [])]).toEqual([spoken])
  })

  it('does not pair a waiting typed message with the answer to an older question', async () => {
    const { live, rows, answer, typed } = setup()
    live.value = true
    await nextTick()
    answer('An older answer.')
    const question = typed('And now this?')
    await nextTick()

    expect([...(rows.value ?? [])]).toEqual([question])
  })

  it('gives way to a picture on the stage and comes back after it', async () => {
    const { live, media, onShown, chat, answer } = setup()
    live.value = true
    await nextTick()
    answer('Hi there')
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
    const { live, chat, answer } = setup()
    live.value = true
    await nextTick()
    answer('Hi there')
    await nextTick()

    live.value = false
    await nextTick()

    expect(chat.value).toBe(false)
  })

  it('names only the latest answer from Synaplan', async () => {
    const { store, live, media, answerId, answer } = setup()
    expect(answerId.value).toBeNull()

    live.value = true
    await nextTick()
    store.addMessage('user', [{ type: 'text', content: 'Hello' }])
    expect(answerId.value).toBeNull()

    const first = answer('Sunny today.')
    expect(answerId.value).toBe(first)

    store.addMessage('user', [{ type: 'text', content: 'Thanks' }])
    store.addMessage('assistant', [{ type: 'text', content: 'You are welcome.' }])
    expect(answerId.value).toBe(first)

    const second = answer('Rain tomorrow.')
    expect(answerId.value).toBe(second)

    media.value = [{ id: 'm1', type: 'image', url: '/up/a.png' }]
    expect(answerId.value).toBeNull()
  })

  it('forgets the answers of the call before', async () => {
    const { live, chat, answer } = setup()
    live.value = true
    await nextTick()
    answer('Sunny today.')
    live.value = false
    await nextTick()

    live.value = true
    await nextTick()

    expect(chat.value).toBe(false)
  })
})
