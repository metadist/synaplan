import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { useMemoriesStore } from '@/stores/userMemories'
import type { UserMemory } from '@/services/api/userMemoriesApi'
import { useMemoryDeleteQueue } from '@/composables/useMemoryDeleteQueue'
import { useExtractedMemoryPoll } from '@/composables/useExtractedMemoryPoll'
import { useChatMemoryEditing } from '@/composables/useChatMemoryEditing'

export type SuggestedMemory = UserMemory & { toastId: number }

/**
 * The memories a chat shows: suggestion toasts after an answer, the pill for
 * memories saved in the background, editing and deleting one in place, and
 * opening one on the Memories page from a badge.
 */
export function useChatMemories() {
  const router = useRouter()
  const memoriesStore = useMemoriesStore()
  const suggestions = ref<SuggestedMemory[]>([])
  let nextToastId = 0

  function dismiss(toastId: number): void {
    const index = suggestions.value.findIndex((memory) => memory.toastId === toastId)
    if (index !== -1) suggestions.value.splice(index, 1)
  }

  // A deleted memory takes every toast that still offers it along, so no
  // Edit or Dismiss is left pointing at a memory that is gone.
  const deleteQueue = useMemoryDeleteQueue(async (id) => {
    await memoriesStore.removeMemory(id)
    suggestions.value = suggestions.value.filter((memory) => memory.id !== id)
  })

  const poll = useExtractedMemoryPoll(deleteQueue.ask)
  const editing = useChatMemoryEditing(dismiss)

  /** Opens the Memories page; browser Back returns to this chat. */
  function openOnMemoriesPage(memory: UserMemory): void {
    void router.push({ path: '/memories', query: { highlight: String(memory.id) } })
  }

  return {
    suggestions,
    suggest(memory: UserMemory): void {
      suggestions.value.push({ ...memory, toastId: nextToastId++ })
    },
    dismiss,
    discard(memory: SuggestedMemory): void {
      dismiss(memory.toastId)
      deleteQueue.ask(memory)
    },
    pillVisible: poll.memoryToastVisible,
    pillMessage: poll.memoryToastMessage,
    schedulePoll: poll.scheduleMemoryPoll,
    deleteDialogOpen: deleteQueue.isOpen,
    deleting: deleteQueue.current,
    askDelete: deleteQueue.ask,
    keep: deleteQueue.keep,
    remove: deleteQueue.remove,
    editDialogOpen: editing.isMemoryEditDialogOpen,
    editingMemory: editing.editingMemory,
    categories: editing.availableMemoryCategories,
    edit: editing.handleMemoryEdit,
    closeEdit: editing.closeMemoryEditDialog,
    saveEdit: editing.handleMemoryEditSave,
    saveEasy: editing.handleMemoryEasySave,
    openOnMemoriesPage,
    /**
     * The `open-memory-dialog` window event a memory badge sends. An event
     * without a real memory id leaves the chat where it is.
     */
    onOpenDialogEvent(event: Event): void {
      const memory = (event as CustomEvent<{ memory?: UserMemory }>).detail?.memory
      if (memory && Number.isInteger(memory.id) && memory.id > 0) openOnMemoriesPage(memory)
    },
  }
}
