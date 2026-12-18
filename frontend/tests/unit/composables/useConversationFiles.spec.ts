import { describe, expect, it, beforeEach, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { nextTick } from 'vue'

import { useConversationFiles } from '@/composables/useConversationFiles'
import { conversationFilesApi } from '@/services/api/conversationFilesApi'
import { useAuthStore } from '@/stores/auth'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore, type Message } from '@/stores/history'
import { useIncognitoStore } from '@/stores/incognito'

vi.mock('@/services/api/conversationFilesApi', () => ({
  conversationFilesApi: {
    getConversationFiles: vi.fn(),
  },
}))

vi.mock('@/services/authService', () => ({
  authService: {
    isAuthenticated: () => true,
    getUser: () => ({ value: { id: 1, email: 'demo@synaplan.com', level: 'NEW' } }),
    getImpersonator: () => ({ value: null }),
  },
}))

vi.mock('@/services/api/httpClient', () => ({
  httpClient: vi.fn(),
  getConfigSync: () => ({ features: {} }),
}))

const apiFile = {
  id: 88,
  reference: 'file:88',
  name: 'generated.docx',
  category: 'document' as const,
  origin: 'generated' as const,
  fileType: 'docx',
  messageId: 200,
  hasText: true,
}

describe('useConversationFiles', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    localStorage.clear()
    vi.mocked(conversationFilesApi.getConversationFiles).mockReset()
    vi.mocked(conversationFilesApi.getConversationFiles).mockResolvedValue({
      success: true,
      files: [],
    })

    const auth = useAuthStore()
    auth.user = { id: 1, email: 'demo@synaplan.com', level: 'NEW' }
  })

  it('lists snake_case files from loaded history messages', async () => {
    const history = useHistoryStore()
    history.messages.push({
      id: 'm1',
      role: 'user',
      parts: [{ type: 'text', content: 'see this' }],
      timestamp: new Date(),
      backend_message_id: 100,
      files: [
        {
          file_id: 77,
          filename: 'contract.pdf',
          file_type: 'pdf',
        },
      ],
    } as unknown as Message)

    const { files } = useConversationFiles()
    await nextTick()

    expect(files.value).toEqual([
      {
        id: 77,
        reference: 'file:77',
        name: 'contract.pdf',
        category: 'document',
        origin: 'uploaded',
        fileType: 'pdf',
        messageId: 100,
        hasText: false,
      },
    ])
  })

  it('refreshes the API catalog when a streaming turn finishes', async () => {
    const chats = useChatsStore()
    chats.setActiveChat(7)
    const history = useHistoryStore()
    const { files } = useConversationFiles()
    await nextTick()
    await Promise.resolve()

    expect(conversationFilesApi.getConversationFiles).toHaveBeenCalledTimes(1)
    expect(files.value).toEqual([])

    vi.mocked(conversationFilesApi.getConversationFiles).mockResolvedValueOnce({
      success: true,
      files: [apiFile],
    })

    const streamingId = history.addStreamingMessage('assistant')
    await nextTick()
    history.finishStreamingMessage(streamingId)
    await nextTick()
    await Promise.resolve()

    expect(conversationFilesApi.getConversationFiles).toHaveBeenCalledTimes(2)
    expect(files.value.map((file) => file.name)).toContain('generated.docx')
  })

  it('drops a dismissed file from the list before the server answers', async () => {
    const history = useHistoryStore()
    history.messages.push({
      id: 'm1',
      role: 'user',
      parts: [{ type: 'text', content: 'see this' }],
      timestamp: new Date(),
      backend_message_id: 100,
      files: [
        {
          id: 77,
          filename: 'contract.pdf',
          fileType: 'pdf',
          filePath: '4/contract.pdf',
        },
      ],
    } as unknown as Message)

    const { files, dismiss } = useConversationFiles()
    await nextTick()
    expect(files.value).toHaveLength(1)

    const undo = dismiss(77)
    expect(files.value).toEqual([])

    undo()
    await nextTick()
    expect(files.value.map((file) => file.id)).toEqual([77])
  })
  it('shows only the incognito transcript files, not the chat left behind', async () => {
    const chats = useChatsStore()
    chats.setActiveChat(7)
    vi.mocked(conversationFilesApi.getConversationFiles).mockResolvedValueOnce({
      success: true,
      files: [apiFile],
    })
    const { files } = useConversationFiles()
    await nextTick()
    await Promise.resolve()
    expect(files.value.map((file) => file.id)).toEqual([88])

    const incognito = useIncognitoStore()
    incognito.startSession()
    await nextTick()
    await Promise.resolve()

    expect(files.value).toEqual([])
    expect(conversationFilesApi.getConversationFiles).toHaveBeenCalledTimes(1)

    vi.mocked(conversationFilesApi.getConversationFiles).mockResolvedValueOnce({
      success: true,
      files: [apiFile],
    })
    await incognito.endSession()
    await nextTick()
    await Promise.resolve()

    expect(conversationFilesApi.getConversationFiles).toHaveBeenCalledTimes(2)
    expect(files.value.map((file) => file.id)).toEqual([88])
  })

  it('drops a catalog answer that arrives after incognito started', async () => {
    const chats = useChatsStore()
    let answer: (value: { success: boolean; files: (typeof apiFile)[] }) => void = () => {}
    vi.mocked(conversationFilesApi.getConversationFiles).mockReturnValueOnce(
      new Promise((resolve) => {
        answer = resolve
      })
    )
    chats.setActiveChat(7)
    const { files } = useConversationFiles()
    await nextTick()

    useIncognitoStore().startSession()
    await nextTick()
    answer({ success: true, files: [apiFile] })
    await Promise.resolve()
    await Promise.resolve()

    expect(files.value).toEqual([])
  })
})
