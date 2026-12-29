import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import MessageText from '@/components/MessageText.vue'
import { useMemoriesStore } from '@/stores/userMemories'
import { ApiError } from '@/services/api/httpClient'
import type { UserMemory } from '@/services/api/userMemoriesApi'

// An answer can cite a memory that was deleted since (#3527). The server
// says so with a 404, and then the citation shows nothing: no spinner that
// runs for half a minute, no grey "[Memory:ID]" badge.

const { getMemories, getMemoryById, deleteMemory } = vi.hoisted(() => ({
  getMemories: vi.fn(),
  getMemoryById: vi.fn(),
  deleteMemory: vi.fn(),
}))

vi.mock('@/services/api/httpClient', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/httpClient')>()),
  getConfigSync: () => ({ features: { memoryService: true } }),
}))

vi.mock('@/services/api/userMemoriesApi', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/services/api/userMemoriesApi')>()),
  getMemories,
  getMemoryById,
  deleteMemory,
  getCategories: vi.fn().mockResolvedValue([]),
}))

const GONE_ID = 1796649562357527

const kept: UserMemory = {
  id: 42,
  category: 'personal',
  key: 'city',
  value: 'Münster',
  source: 'user_created',
  messageId: null,
  created: 1,
  updated: 1,
}

function messageTextEl(wrapper: ReturnType<typeof mount>): HTMLElement {
  return wrapper.get('[data-testid="message-text"]').element as HTMLElement
}

async function settle(): Promise<void> {
  await vi.advanceTimersByTimeAsync(0)
  await flushPromises()
}

describe('MessageText [Memory:ID] of a memory that is gone', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    setActivePinia(createPinia())
    vi.clearAllMocks()
    getMemories.mockResolvedValue([kept])
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('shows no badge once the server says the memory does not exist', async () => {
    getMemoryById.mockResolvedValue(null)

    const wrapper = mount(MessageText, {
      props: {
        content: `Deine Lieblingsfarbe ist Teal. [Memory:${GONE_ID}] Du wohnst in Münster. [Memory:42]`,
      },
    })
    await settle()

    const el = messageTextEl(wrapper)
    expect(getMemoryById).toHaveBeenCalledExactlyOnceWith(GONE_ID)
    expect(el.querySelector('.animate-spin')).toBeNull()
    expect(el.querySelector('.memory-ref--missing')).toBeNull()
    expect(el.querySelector(`[data-memory-id="${GONE_ID}"]`)).toBeNull()
    expect(el.textContent).not.toContain('[Memory:')
    expect(el.textContent).toContain('Deine Lieblingsfarbe ist Teal.')
    expect(el.querySelector('[data-memory-id="42"]')).not.toBeNull()

    // It is not asked for again, however long the message stays on screen.
    await vi.advanceTimersByTimeAsync(120_000)
    expect(getMemoryById).toHaveBeenCalledTimes(1)
  })

  it('keeps waiting when the server could not be asked', async () => {
    getMemoryById.mockRejectedValue(new ApiError(503, 'Service unavailable'))

    const wrapper = mount(MessageText, {
      props: { content: `Deine Lieblingsfarbe ist Teal. [Memory:${GONE_ID}]` },
    })
    await settle()

    expect(useMemoriesStore().goneIds.has(GONE_ID)).toBe(false)
    expect(messageTextEl(wrapper).querySelector('.animate-spin')).not.toBeNull()
  })

  it('asks again after a failed lookup, and the answer then counts', async () => {
    getMemoryById.mockRejectedValueOnce(new ApiError(503, 'Service unavailable'))
    getMemoryById.mockResolvedValue(null)

    const wrapper = mount(MessageText, {
      props: { content: `Deine Lieblingsfarbe ist Teal. [Memory:${GONE_ID}]` },
    })
    await settle()
    expect(getMemoryById).toHaveBeenCalledTimes(1)

    await vi.advanceTimersByTimeAsync(1_000)
    await flushPromises()

    expect(getMemoryById).toHaveBeenCalledTimes(2)
    expect(useMemoriesStore().goneIds.has(GONE_ID)).toBe(true)
    expect(messageTextEl(wrapper).querySelector('.animate-spin')).toBeNull()
    expect(messageTextEl(wrapper).textContent).not.toContain('[Memory:')
  })

  it('drops the spinner of a citation that was written with a blank', async () => {
    getMemoryById.mockResolvedValue(null)

    const wrapper = mount(MessageText, {
      props: { content: `Deine Lieblingsfarbe ist Teal. [Memory :${GONE_ID}]` },
    })
    await settle()

    const el = messageTextEl(wrapper)
    expect(el.querySelector('.animate-spin')).toBeNull()
    expect(el.textContent).not.toContain('[Memory')
  })

  it('shows no badge for a deleted memory that a late list read brings back', async () => {
    const store = useMemoriesStore()
    store.memories = [kept]
    deleteMemory.mockResolvedValue(undefined)

    const wrapper = mount(MessageText, { props: { content: 'Du wohnst in Münster. [Memory:42]' } })
    await settle()
    getMemories.mockResolvedValue([])
    await store.removeMemory(42, { silent: true })
    await settle()

    // The list read that started before the delete lands after it.
    store.memories = [kept]
    await settle()

    expect(messageTextEl(wrapper).querySelector('[data-memory-id="42"]')).toBeNull()
  })

  it('asks the server again after a sign-out, a 404 of the last account is forgotten', async () => {
    getMemoryById.mockResolvedValue(null)
    const store = useMemoriesStore()

    expect(await store.fetchMemoryById(GONE_ID)).toBeNull()
    expect(store.goneIds.has(GONE_ID)).toBe(true)

    store.$reset()
    expect(store.goneIds.has(GONE_ID)).toBe(false)
    expect(await store.fetchMemoryById(GONE_ID)).toBeNull()

    expect(getMemoryById).toHaveBeenCalledTimes(2)
    expect(store.goneIds.has(GONE_ID)).toBe(true)
  })

  it('drops the badge of a memory the person deletes while the answer is on screen', async () => {
    const store = useMemoriesStore()
    store.memories = [kept]
    deleteMemory.mockResolvedValue(undefined)

    const wrapper = mount(MessageText, { props: { content: 'Du wohnst in Münster. [Memory:42]' } })
    await settle()
    expect(messageTextEl(wrapper).querySelector('[data-memory-id="42"]')).not.toBeNull()

    getMemories.mockResolvedValue([])
    await store.removeMemory(42, { silent: true })
    await settle()

    const el = messageTextEl(wrapper)
    expect(el.querySelector('[data-memory-id="42"]')).toBeNull()
    expect(el.querySelector('.animate-spin')).toBeNull()
    expect(el.textContent).toContain('Du wohnst in Münster.')
    expect(getMemoryById).not.toHaveBeenCalled()
  })

  it('drops a citation written in small letters once the memory is gone', async () => {
    getMemoryById.mockResolvedValue(null)

    const wrapper = mount(MessageText, {
      props: { content: `Deine Lieblingsfarbe ist Teal. [memory:${GONE_ID}]` },
    })
    await settle()

    const el = messageTextEl(wrapper)
    expect(getMemoryById).toHaveBeenCalledExactlyOnceWith(GONE_ID)
    expect(el.querySelector('.animate-spin')).toBeNull()
    expect(el.textContent).not.toContain('[memory')
  })

  it('drops a citation with a blank before its closing bracket once the memory is gone', async () => {
    getMemoryById.mockResolvedValue(null)

    const wrapper = mount(MessageText, {
      props: { content: `Deine Lieblingsfarbe ist Teal. [Memory:${GONE_ID} ]` },
    })
    await settle()

    const el = messageTextEl(wrapper)
    expect(getMemoryById).toHaveBeenCalledExactlyOnceWith(GONE_ID)
    expect(el.querySelector('.animate-spin')).toBeNull()
    expect(el.querySelector('.memory-ref--missing')).toBeNull()
    expect(el.textContent).not.toContain('[Memory')
  })

  it('shows the badge of a cut id whose own lookup found nothing once the list brings the memory', async () => {
    // The cut id is no memory of its own, so the server answers 404 for it.
    getMemoryById.mockResolvedValue(null)
    const store = useMemoriesStore()

    const wrapper = mount(MessageText, {
      props: { content: 'Du magst Grün. [Memory:17966495623...]' },
    })
    await settle()
    expect(store.goneIds.has(17966495623)).toBe(true)

    store.memories = [kept, { ...kept, id: GONE_ID, key: 'color', value: 'Grün' }]
    await settle()

    expect(messageTextEl(wrapper).querySelector('[data-memory-id]')).not.toBeNull()
  })

  it('shows no badge for a cut id when the memory it means was deleted and a late list brings it back', async () => {
    getMemoryById.mockResolvedValue(null)
    const long: UserMemory = { ...kept, id: GONE_ID, key: 'color', value: 'Grün' }
    getMemories.mockResolvedValue([long])
    const store = useMemoriesStore()
    store.memories = [long]
    deleteMemory.mockResolvedValue(undefined)

    const wrapper = mount(MessageText, {
      props: { content: 'Du magst Grün. [Memory:1796649562357...]' },
    })
    await settle()
    expect(messageTextEl(wrapper).querySelector('[data-memory-id]')).not.toBeNull()

    getMemories.mockResolvedValue([])
    await store.removeMemory(GONE_ID, { silent: true })
    await settle()

    // The list read that started before the delete lands after it.
    store.memories = [long]
    await settle()

    expect(messageTextEl(wrapper).querySelector('[data-memory-id]')).toBeNull()
  })
})
