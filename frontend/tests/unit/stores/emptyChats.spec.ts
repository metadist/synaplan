import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { ref } from 'vue'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore } from '@/stores/history'

vi.mock('@/services/authService', () => ({
  authService: { isAuthenticated: () => true, getUser: () => ref({ id: 7 }) },
}))
const httpClientMock = vi.hoisted(() => vi.fn())
vi.mock('@/services/api/httpClient', () => ({ httpClient: httpClientMock }))

interface ServerChat {
  id: number
  title: string
  messages: number
  running?: boolean
  pinned?: boolean
  publicLink?: boolean
  sharedWith?: number
}

/** The server as it is now; the list in the tab may be older. */
let server: ServerChat[] = []
let calls: string[] = []
/** What a request answers instead, by "METHOD url". */
let failures: Record<string, unknown> = {}
let nextId = 100

function apiError(status: number): Error {
  return Object.assign(new Error(`HTTP ${status}`), { name: 'ApiError', status })
}

function row(chat: ServerChat) {
  return {
    id: chat.id,
    title: chat.title,
    createdAt: '2026-01-01T00:00:00.000Z',
    updatedAt: `2026-01-01T00:00:${String(chat.id % 60).padStart(2, '0')}.000Z`,
    messageCount: chat.messages,
    firstMessagePreview: chat.messages > 0 ? chat.title : null,
    source: 'web' as const,
    pinned: chat.pinned === true,
    isShared: chat.publicLink === true,
    shareSummary: { everyone: false, people: chat.sharedWith ?? 0, groups: [] },
  }
}

function answer(method: string, url: string): unknown {
  const chat = server.find((item) => url.startsWith(`/api/v1/chats/${item.id}`))
  if (method === 'POST' && url === '/api/v1/chats') {
    const created = { id: nextId++, title: 'New Chat', messages: 0 }
    server.push(created)
    return { success: true, chat: row(created) }
  }
  if (url.startsWith('/api/v1/chats?')) {
    return { success: true, chats: server.map(row), activeRunChatIds: [], hasMore: false }
  }
  if (!chat) throw apiError(404)
  if (method === 'DELETE') {
    const kept = chat.pinned || chat.publicLink || (chat.sharedWith ?? 0) > 0
    if (url.endsWith('?onlyIfEmpty=true') && (chat.messages > 0 || chat.running || kept)) {
      throw apiError(409)
    }
    server = server.filter((item) => item !== chat)
    return { success: true }
  }
  return {
    success: true,
    messages: Array.from({ length: Math.min(1, chat.messages) }, () => ({ id: 1 })),
    activeRun: chat.running ? { runId: 'r' } : null,
  }
}

const settle = async () => {
  for (let i = 0; i < 5; i++) await new Promise((resolve) => setTimeout(resolve, 0))
}

async function openTab(chats: ServerChat[], activeId: number) {
  server = chats
  localStorage.setItem('synaplan_active_chat_id', String(activeId))
  const store = useChatsStore()
  await store.loadChats()
  calls = []
  return store
}

/** Written on another device, and no realtime event reached this tab. */
function writeElsewhere(chatId: number, title: string) {
  server = server.map((chat) => (chat.id === chatId ? { ...chat, title, messages: 2 } : chat))
}

const ids = () => server.map((chat) => chat.id).sort((a, b) => a - b)

beforeEach(() => {
  setActivePinia(createPinia())
  localStorage.clear()
  failures = {}
  nextId = 100
  httpClientMock.mockReset()
  httpClientMock.mockImplementation(async (url: string, options?: { method?: string }) => {
    const call = `${options?.method ?? 'GET'} ${url}`
    calls.push(call)
    if (call in failures) throw failures[call]
    return answer(options?.method ?? 'GET', url)
  })
  vi.spyOn(console, 'warn').mockImplementation(() => {})
  vi.spyOn(console, 'error').mockImplementation(() => {})
})

describe('an empty chat the person leaves', () => {
  const kitchen = { id: 2, title: 'Kitchen', messages: 4 }

  it('goes when the server finds it empty, without a new list', async () => {
    const store = await openTab([{ id: 1, title: 'New Chat', messages: 0 }, kitchen], 2)

    await store.tidyAwayLeftChat(1)
    await settle()

    expect(calls).toEqual(['DELETE /api/v1/chats/1?onlyIfEmpty=true'])
    expect(store.chats.map((chat) => chat.id)).toEqual([2])
  })

  it('stays when it was written into elsewhere, and shows up with its title', async () => {
    const store = await openTab([{ id: 1, title: 'New Chat', messages: 0 }, kitchen], 2)
    writeElsewhere(1, 'Trip to Rome')

    await store.tidyAwayLeftChat(1)
    await settle()

    expect(ids()).toEqual([1, 2])
    expect(store.chats.find((chat) => chat.id === 1)).toMatchObject({
      title: 'Trip to Rome',
      messageCount: 2,
    })
    expect(store.railChats.map((chat) => chat.id)).toContain(1)
    expect(store.activeChatId).toBe(2)
    expect(store.error).toBeNull()
    expect(console.warn).not.toHaveBeenCalled()
    expect(console.error).not.toHaveBeenCalled()
  })

  it('leaves the list when another device deleted it already', async () => {
    const store = await openTab([{ id: 1, title: 'New Chat', messages: 0 }, kitchen], 2)
    server = [kitchen]

    await store.tidyAwayLeftChat(1)

    expect(store.chats.map((chat) => chat.id)).toEqual([2])
    expect(store.error).toBeNull()
  })

  it('stays in the list when the request fails', async () => {
    const store = await openTab([{ id: 1, title: 'New Chat', messages: 0 }, kitchen], 2)
    failures['DELETE /api/v1/chats/1?onlyIfEmpty=true'] = new Error('offline')

    await store.tidyAwayLeftChat(1)

    expect(store.chats.map((chat) => chat.id)).toEqual([1, 2])
    expect(store.error).toBeNull()
  })
})

describe('an empty chat the person keeps on purpose', () => {
  const kitchen = { id: 2, title: 'Kitchen', messages: 4 }
  const empty = { id: 1, title: 'New Chat', messages: 0 }
  /** What the composer stored for a chat, as `useInputPersistence` writes it. */
  const draft = (slot: string, chatId: number, value: object, age = 0) =>
    localStorage.setItem(
      `synaplan_input_${slot}_${chatId}`,
      JSON.stringify({ ...value, timestamp: Date.now() - age })
    )

  it.each([
    ['named', { ...empty, title: 'Ideas for the garden' }],
    ['pinned', { ...empty, pinned: true }],
    ['shared by a public link', { ...empty, publicLink: true }],
    ['shared with a person', { ...empty, sharedWith: 1 }],
  ])('is not asked for when it is %s', async (_how, chat) => {
    const store = await openTab([chat, kitchen], 2)

    await store.tidyAwayLeftChat(1)
    await settle()

    expect(calls).toEqual([])
    expect(store.chats.map((item) => item.id).sort()).toEqual([1, 2])
  })

  it.each([
    ['text', 'chat', { message: 'Half a question' }],
    ['a file', 'attach_chat', { files: [{ file_id: 5, filename: 'plan.pdf', file_type: 'pdf' }] }],
    ['a pasted block', 'pasted_chat', { blocks: [{ id: 'a', content: 'pasted' }] }],
  ])('stays with its unsent draft: %s', async (_what, slot, value) => {
    const store = await openTab([empty, kitchen], 2)
    draft(slot, 1, value)

    await store.tidyAwayLeftChat(1)
    await settle()

    expect(calls).toEqual([])
    expect(ids()).toEqual([1, 2])
  })

  it('goes once its draft is older than a draft is kept, or belongs to another chat', async () => {
    const store = await openTab([empty, kitchen], 2)
    draft('chat', 1, { message: 'From this morning' }, 31 * 60 * 1000)
    draft('chat', 2, { message: 'For the kitchen' })

    await store.tidyAwayLeftChat(1)
    await settle()

    expect(calls).toEqual(['DELETE /api/v1/chats/1?onlyIfEmpty=true'])
    expect(ids()).toEqual([2])
  })

  it('New chat neither reuses nor deletes a pinned one, and keeps a spare one with a draft', async () => {
    const store = await openTab(
      [
        { ...empty, pinned: true },
        { id: 3, title: 'New Chat', messages: 0 },
        { id: 4, title: 'New Chat', messages: 0 },
        kitchen,
      ],
      2
    )
    draft('chat', 4, { message: 'Half a question' })

    const chat = await store.findOrCreateEmptyChat()
    await settle()

    expect(chat?.id).toBe(3)
    expect(calls.filter((call) => call.startsWith('DELETE'))).toEqual([])
    expect(ids()).toEqual([1, 2, 3, 4])
  })

  it('a chat pinned on another device stays when this tab still asks', async () => {
    const store = await openTab([empty, kitchen], 2)
    server = [{ ...empty, pinned: true }, kitchen]

    await store.tidyAwayLeftChat(1)
    await settle()

    expect(ids()).toEqual([1, 2])
    expect(store.chats.find((item) => item.id === 1)?.pinned).toBe(true)
  })
})

describe('New chat', () => {
  const empty = (id: number): ServerChat => ({ id, title: 'New Chat', messages: 0 })

  it('reuses one empty chat and deletes the others only if they are empty', async () => {
    const store = await openTab([empty(1), empty(2), empty(3)], 1)
    writeElsewhere(3, 'Trip to Rome')

    const chat = await store.findOrCreateEmptyChat()
    await settle()

    expect(chat?.id).toBe(1)
    expect(store.activeChatId).toBe(1)
    expect(calls.filter((call) => call.startsWith('DELETE'))).toEqual([
      'DELETE /api/v1/chats/2?onlyIfEmpty=true',
      'DELETE /api/v1/chats/3?onlyIfEmpty=true',
    ])
    expect(ids()).toEqual([1, 3])
    expect(store.chats.find((item) => item.id === 3)?.title).toBe('Trip to Rome')
    expect(store.chats.map((item) => item.id)).not.toContain(2)
  })

  it('does not reuse the open chat once it was written into elsewhere', async () => {
    const store = await openTab([empty(1)], 1)
    writeElsewhere(1, 'Trip to Rome')

    const chat = await store.findOrCreateEmptyChat()

    expect(chat?.id).toBe(100)
    expect(store.activeChatId).toBe(100)
    expect(store.chats.find((item) => item.id === 1)?.title).toBe('Trip to Rome')
    expect(store.railChats.find((item) => item.id === 1)?.title).toBe('Trip to Rome')
    expect(ids()).toEqual([1, 100])
  })

  it('does not reuse a chat with a running answer', async () => {
    const store = await openTab([empty(1)], 1)
    server = [{ ...empty(1), running: true }]

    expect((await store.findOrCreateEmptyChat())?.id).toBe(100)
    expect(ids()).toEqual([1, 100])
  })

  it('takes the next empty chat when the first is gone', async () => {
    const store = await openTab([empty(1), empty(2)], 1)
    server = [empty(2)]

    expect((await store.findOrCreateEmptyChat())?.id).toBe(2)
    expect(store.activeChatId).toBe(2)
    expect(calls).not.toContain('POST /api/v1/chats')
  })

  it('opens the empty chat it knows when the check fails', async () => {
    const store = await openTab([empty(1), { id: 2, title: 'Kitchen', messages: 4 }], 2)
    failures['GET /api/v1/chats/1/messages?limit=1'] = new Error('offline')

    expect((await store.findOrCreateEmptyChat())?.id).toBe(1)
    expect(store.activeChatId).toBe(1)
  })

  it('makes one chat for two quick clicks, also when the known one is taken', async () => {
    const store = await openTab([empty(1)], 1)
    writeElsewhere(1, 'Trip to Rome')

    const [first, second] = await Promise.all([
      store.findOrCreateEmptyChat(),
      store.findOrCreateEmptyChat(),
    ])

    expect(first?.id).toBe(100)
    expect(second?.id).toBe(100)
    expect(ids()).toEqual([1, 100])
  })

  it('keeps a chat selected that was picked while the server was asked', async () => {
    const store = await openTab(
      [empty(1), { id: 2, title: 'Kitchen', messages: 4 }, { id: 3, title: 'Garden', messages: 1 }],
      2
    )

    const opened = store.findOrCreateEmptyChat()
    store.setActiveChat(3)
    await opened

    expect(store.activeChatId).toBe(3)
  })

  it('leaves the open chat alone while its messages are on screen', async () => {
    const store = await openTab([empty(1)], 1)
    useHistoryStore().addMessage('user', [{ type: 'text', content: 'Stopped before it was sent' }])

    expect((await store.findOrCreateEmptyChat())?.id).toBe(100)
    expect(ids()).toEqual([1, 100])
  })
})

describe('deleting by hand', () => {
  it('does not ask whether the chat is empty', async () => {
    const store = await openTab([{ id: 2, title: 'Kitchen', messages: 4 }], 2)

    await store.deleteChat(2)

    expect(calls[0]).toBe('DELETE /api/v1/chats/2')
  })
})
