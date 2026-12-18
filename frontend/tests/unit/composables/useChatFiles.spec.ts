import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'

import { useChatFiles } from '@/composables/useChatFiles'
import { conversationFilesApi } from '@/services/api/conversationFilesApi'
import { useChatsStore } from '@/stores/chats'

const notify = { error: vi.fn(), success: vi.fn() }
const dismiss = vi.fn()
const undo = vi.fn()

vi.mock('vue-i18n', () => ({
  useI18n: () => ({ t: (key: string, params?: { name?: string }) => `${key}:${params?.name}` }),
}))
vi.mock('@/composables/useNotification', () => ({ useNotification: () => notify }))
vi.mock('@/composables/useConversationFiles', async () => {
  const { ref } = await import('vue')
  return { useConversationFiles: () => ({ files: ref([]), dismiss }) }
})
vi.mock('@/services/api/conversationFilesApi', () => ({
  conversationFilesApi: { detachConversationFile: vi.fn() },
}))
vi.mock('@/services/api/httpClient', () => ({
  httpClient: vi.fn(),
  getConfigSync: () => ({ features: {} }),
}))

const detach = vi.mocked(conversationFilesApi.detachConversationFile)

const dragWithFiles = () =>
  ({ dataTransfer: { types: ['Files'], files: [] } }) as unknown as DragEvent

describe('useChatFiles', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.clearAllMocks()
    dismiss.mockReturnValue(undo)
    useChatsStore().activeChatId = 7
  })

  it('takes a file out of the chat and confirms it', async () => {
    detach.mockResolvedValue({ success: true } as never)
    const files = useChatFiles(() => null)

    await files.remove({ id: 3, name: 'notes.txt' })

    expect(dismiss).toHaveBeenCalledWith(3)
    expect(detach).toHaveBeenCalledWith(7, 3)
    expect(notify.success).toHaveBeenCalledWith('chat.conversationFiles.deleted:notes.txt')
    expect(undo).not.toHaveBeenCalled()
  })

  it('puts the file back when the server refuses', async () => {
    detach.mockRejectedValue(new Error('nope'))
    const files = useChatFiles(() => null)

    await files.remove({ id: 3, name: 'notes.txt' })

    expect(undo).toHaveBeenCalled()
    expect(notify.error).toHaveBeenCalledWith('chat.conversationFiles.deleteFailed:notes.txt')
  })

  it('does nothing for a file without an id or without an open chat', async () => {
    const files = useChatFiles(() => null)
    await files.remove({ id: null, name: 'x' })
    useChatsStore().activeChatId = null
    await files.remove({ id: 3, name: 'x' })

    expect(dismiss).not.toHaveBeenCalled()
    expect(detach).not.toHaveBeenCalled()
  })

  it('shows the drop overlay only while a composer can take the files', () => {
    let composer: { uploadFiles: () => void; attachExistingFile: () => void } | null = null
    const files = useChatFiles(() => composer)

    files.drop.onDragEnter(dragWithFiles())
    expect(files.drop.dragging.value).toBe(false)

    composer = { uploadFiles: vi.fn(), attachExistingFile: vi.fn() }
    files.drop.onDragEnter(dragWithFiles())
    expect(files.drop.dragging.value).toBe(true)
  })
})
