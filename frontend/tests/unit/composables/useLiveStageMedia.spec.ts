import { beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick, ref } from 'vue'
import { createPinia, setActivePinia } from 'pinia'
import { useLiveStageMedia } from '@/composables/useLiveStageMedia'
import { useHistoryStore } from '@/stores/history'

vi.mock('@/services/api', () => ({ chatApi: {} }))

vi.mock('@/services/authService', () => ({
  authService: { isAuthenticated: () => true },
}))

describe('useLiveStageMedia', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
  })

  it('shows nothing outside a live conversation', () => {
    const store = useHistoryStore()
    store.addMessage('assistant', [{ type: 'image', url: '/fox.png' }])

    expect(useLiveStageMedia(() => false).value).toEqual([])
  })

  it('shows a picture made during the conversation, not an older one', async () => {
    const store = useHistoryStore()
    store.addMessage('assistant', [{ type: 'image', url: '/old.png' }])
    const live = ref(false)
    const media = useLiveStageMedia(() => live.value)

    live.value = true
    await nextTick()
    expect(media.value).toEqual([])

    store.addMessage('user', [{ type: 'text', content: 'Draw a fox' }])
    store.addMessage('assistant', [{ type: 'image', url: '/fox.png' }])

    expect(media.value.map((item) => item.url)).toEqual(['/fox.png'])
  })

  it('starts the next conversation without the last one\u2019s pictures', async () => {
    const store = useHistoryStore()
    const live = ref(true)
    const media = useLiveStageMedia(() => live.value)
    store.addMessage('assistant', [{ type: 'image', url: '/fox.png' }])
    expect(media.value).toHaveLength(1)

    live.value = false
    await nextTick()
    live.value = true
    await nextTick()

    expect(media.value).toEqual([])
  })
})
