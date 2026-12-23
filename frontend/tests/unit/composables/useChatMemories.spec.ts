import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ref } from 'vue'
import type { UserMemory } from '@/services/api/userMemoriesApi'

const push = vi.fn(async () => {})
const removeMemory = vi.fn(async () => {})
const ask = vi.fn()
const queue = { isOpen: ref(false), current: ref(null), ask, keep: vi.fn(), remove: vi.fn() }
const poll = {
  memoryToastVisible: ref(false),
  memoryToastMessage: ref(''),
  scheduleMemoryPoll: vi.fn(),
}
let dismissFromEditor: (toastId: number) => void = () => {}
const editing = {
  isMemoryEditDialogOpen: ref(false),
  editingMemory: ref(null),
  availableMemoryCategories: ref<string[]>([]),
  handleMemoryEdit: vi.fn((memory: { toastId: number }) => dismissFromEditor(memory.toastId)),
  closeMemoryEditDialog: vi.fn(),
  handleMemoryEditSave: vi.fn(),
  handleMemoryEasySave: vi.fn(),
}
let deleteFromQueue: (id: number) => Promise<unknown> = async () => {}
let offerDeleteFromPoll: (memory: UserMemory) => void = () => {}

vi.mock('vue-router', () => ({ useRouter: () => ({ push }) }))
vi.mock('@/stores/userMemories', () => ({ useMemoriesStore: () => ({ removeMemory }) }))
vi.mock('@/composables/useMemoryDeleteQueue', () => ({
  useMemoryDeleteQueue: (remove: (id: number) => Promise<unknown>) => {
    deleteFromQueue = remove
    return queue
  },
}))
vi.mock('@/composables/useExtractedMemoryPoll', () => ({
  useExtractedMemoryPoll: (offerDelete: (memory: UserMemory) => void) => {
    offerDeleteFromPoll = offerDelete
    return poll
  },
}))
vi.mock('@/composables/useChatMemoryEditing', () => ({
  useChatMemoryEditing: (dismiss: (toastId: number) => void) => {
    dismissFromEditor = dismiss
    return editing
  },
}))

const { useChatMemories } = await import('@/composables/useChatMemories')

const memory = (id: number) => ({ id, key: `k${id}`, value: `v${id}` }) as unknown as UserMemory

beforeEach(() => vi.clearAllMocks())

describe('useChatMemories', () => {
  it('shows each suggested memory as its own toast and closes the one dismissed', () => {
    const memories = useChatMemories()
    memories.suggest(memory(1))
    memories.suggest(memory(1))
    memories.suggest(memory(2))
    const [first, second, third] = memories.suggestions.value
    expect(new Set([first.toastId, second.toastId, third.toastId]).size).toBe(3)
    memories.dismiss(second.toastId)
    expect(memories.suggestions.value.map((m) => m.toastId)).toEqual([first.toastId, third.toastId])
    memories.dismiss(999)
    expect(memories.suggestions.value).toHaveLength(2)
  })

  it('discarding a suggestion closes its toast and asks before deleting it', () => {
    const memories = useChatMemories()
    memories.suggest(memory(3))
    const suggested = memories.suggestions.value[0]
    memories.discard(suggested)
    expect(memories.suggestions.value).toHaveLength(0)
    expect(ask).toHaveBeenCalledWith(suggested)
  })

  it('editing a suggestion closes its toast', () => {
    const memories = useChatMemories()
    memories.suggest(memory(4))
    memories.edit(memories.suggestions.value[0])
    expect(memories.suggestions.value).toHaveLength(0)
  })

  it('deletes through the store and lets the background pill ask to delete', async () => {
    const memories = useChatMemories()
    await deleteFromQueue(7)
    expect(removeMemory).toHaveBeenCalledWith(7)
    offerDeleteFromPoll(memory(8))
    expect(ask).toHaveBeenCalledWith(memory(8))
    expect(memories.schedulePoll).toBe(poll.scheduleMemoryPoll)
  })

  it('a deleted memory closes every toast that still offers it', async () => {
    const memories = useChatMemories()
    memories.suggest(memory(9))
    memories.suggest(memory(9))
    memories.suggest(memory(10))
    await deleteFromQueue(9)
    expect(memories.suggestions.value.map((m) => m.id)).toEqual([10])
  })

  it('keeps the toasts when the delete fails', async () => {
    const memories = useChatMemories()
    memories.suggest(memory(11))
    removeMemory.mockRejectedValueOnce(new Error('boom'))
    await expect(deleteFromQueue(11)).rejects.toThrow('boom')
    expect(memories.suggestions.value).toHaveLength(1)
  })

  it('opens a memory badge on the Memories page', () => {
    const memories = useChatMemories()
    memories.onOpenDialogEvent(
      new CustomEvent('open-memory-dialog', { detail: { memory: memory(5) } })
    )
    expect(push).toHaveBeenCalledWith({ path: '/memories', query: { highlight: '5' } })
    memories.onOpenDialogEvent(new CustomEvent('open-memory-dialog', { detail: {} }))
    memories.onOpenDialogEvent(new Event('open-memory-dialog'))
    memories.onOpenDialogEvent(
      new CustomEvent('open-memory-dialog', { detail: { memory: { id: 'x' } } })
    )
    memories.onOpenDialogEvent(
      new CustomEvent('open-memory-dialog', { detail: { memory: memory(0) } })
    )
    expect(push).toHaveBeenCalledTimes(1)
  })
})
