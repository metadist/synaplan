import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h } from 'vue'
import { useSharedChatLive } from '@/composables/useSharedChatLive'
import { ApiError } from '@/services/api/httpClient'
import type { AnswerInTheMaking, LiveChatState } from '@/services/api/sharedChatApi'
import { useAuthStore } from '@/stores/auth'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore, type Message } from '@/stores/history'
import { useSharedChatStore } from '@/stores/sharedChat'
import { ownPeople } from '@/utils/messagePeople'

const api = vi.hoisted(() => ({ live: vi.fn(), members: vi.fn() }))
vi.mock('@/services/api/sharedChatApi', () => ({
  fetchLiveChat: api.live,
  fetchChatMembers: api.members,
}))
vi.mock('vue-i18n', async (original) => ({
  ...(await original<typeof import('vue-i18n')>()),
  useI18n: () => ({ t: (key: string) => key }),
}))

const ANA = 1
const BEN = 2
const CHAT = 5
const people = [
  { userId: ANA, name: 'Ana', initials: 'A', colorIndex: 0, role: 'owner' },
  { userId: BEN, name: 'Ben', initials: 'B', colorIndex: 1, role: 'member' },
]
const answer = (over: Partial<AnswerInTheMaking> = {}): AnswerInTheMaking => ({
  turn: 't1',
  questionId: 11,
  messageId: null,
  replyTo: BEN,
  mine: false,
  paused: false,
  from: 0,
  seq: 1,
  text: 'Two ',
  ...over,
})
const state = (over: Partial<LiveChatState> = {}): LiveChatState => ({
  access: 'owner',
  mark: 'm1',
  answer: null,
  ...over,
})
const row = (id: number, who: number, over: Partial<Message> = {}): Message => ({
  id: `backend-${id}`,
  role: 'user',
  parts: [],
  timestamp: new Date(0),
  backendMessageId: id,
  people: ownPeople('user', who, id),
  ...over,
})

let wrapper: VueWrapper | null = null
const options = {
  isStreaming: vi.fn(() => false),
  resume: vi.fn(async () => undefined),
  recordVersion: vi.fn(async () => undefined),
}
/** The mark the next read of the messages brings, and what it does to them. */
let nextMark: string | null = 'm1'
let onReload: () => void = () => {}

async function open() {
  const chats = useChatsStore()
  const history = useHistoryStore()
  const shared = useSharedChatStore()
  useAuthStore().user = { id: ANA } as never
  chats.activeChatId = CHAT
  chats.conversationAccess = 'owner'
  vi.spyOn(chats, 'loadConversationAccess').mockResolvedValue(undefined as never)
  vi.spyOn(history, 'loadMessages').mockImplementation(async () => {
    onReload()
    shared.opened(CHAT, nextMark)
  })
  shared.opened(CHAT, 'm1')
  wrapper = mount(
    defineComponent({
      setup() {
        useSharedChatLive(options)
        return () => h('div')
      },
    })
  )
  await flushPromises()
  return { chats, history, shared }
}
async function nextLook() {
  useSharedChatStore().lookNow()
  await flushPromises()
}

beforeEach(() => {
  setActivePinia(createPinia())
  vi.clearAllMocks()
  options.isStreaming.mockReturnValue(false)
  api.live.mockResolvedValue(state())
  api.members.mockResolvedValue(people)
  nextMark = 'm1'
  onReload = () => {}
})
afterEach(() => {
  wrapper?.unmount()
  wrapper = null
})

describe('useSharedChatLive', () => {
  it('asks nothing in an ordinary chat', async () => {
    const chats = useChatsStore()
    chats.activeChatId = CHAT
    wrapper = mount(
      defineComponent({
        setup() {
          useSharedChatLive(options)
          return () => h('div')
        },
      })
    )
    useSharedChatStore().opened(CHAT, null)
    await flushPromises()
    expect(api.live).not.toHaveBeenCalled()
    expect(api.members).not.toHaveBeenCalled()
  })

  it('reads the messages again only when something changed', async () => {
    const { history } = await open()
    expect(history.loadMessages).not.toHaveBeenCalled()
    api.live.mockResolvedValue(state({ mark: 'm2' }))
    nextMark = 'm2'
    await nextLook()
    expect(history.loadMessages).toHaveBeenCalledTimes(1)
    expect(history.loadMessages).toHaveBeenCalledWith(CHAT, 0, 50, true)
    await nextLook()
    expect(history.loadMessages).toHaveBeenCalledTimes(1)
  })

  it('follows somebody else’s answer from where it is', async () => {
    const { shared } = await open()
    api.live.mockResolvedValueOnce(state({ answer: answer() }))
    await nextLook()
    expect(shared.answer).toMatchObject({ turn: 't1', replyTo: BEN, paused: false })
    expect(shared.answer?.parts[0]?.content).toContain('Two')
    api.live.mockResolvedValueOnce(state({ answer: answer({ from: 1, seq: 2, text: 'metres' }) }))
    await nextLook()
    expect(api.live).toHaveBeenLastCalledWith(CHAT, { turn: 't1', seq: 1 })
  })

  it('has the finished answer before its words leave', async () => {
    const { shared, history } = await open()
    api.live.mockResolvedValueOnce(state({ answer: answer() }))
    await nextLook()
    let shownWhileLoading: unknown = null
    onReload = () => (shownWhileLoading = shared.answer)
    await nextLook()
    expect(history.loadMessages).toHaveBeenCalledTimes(1)
    expect(shownWhileLoading).not.toBeNull()
    expect(shared.answer).toBeNull()
  })

  it('picks the reader’s own waiting answer up once, and not while they are answered here', async () => {
    const { shared } = await open()
    api.live.mockResolvedValue(state({ answer: answer({ mine: true, replyTo: ANA, text: '' }) }))
    options.isStreaming.mockReturnValue(true)
    await nextLook()
    expect(options.resume).not.toHaveBeenCalled()
    options.isStreaming.mockReturnValue(false)
    await nextLook()
    await nextLook()
    expect(options.resume).toHaveBeenCalledTimes(1)
    expect(shared.answer).toBeNull()
  })

  it('learns at once that the right has changed', async () => {
    const { chats } = await open()
    api.live.mockResolvedValue(state({ access: 'read' }))
    await nextLook()
    expect(chats.loadConversationAccess).toHaveBeenCalledWith(CHAT)
  })

  it.each([403, 404])(
    'takes the words away when the chat is closed to the reader (%s)',
    async (status) => {
      const { shared, chats, history } = await open()
      api.live.mockResolvedValueOnce(state({ answer: answer() }))
      await nextLook()
      api.live.mockRejectedValue(new ApiError(status, 'gone'))
      nextMark = null
      await nextLook()
      expect(shared.answer).toBeNull()
      expect(shared.active).toBe(false)
      expect(history.loadMessages).toHaveBeenCalledTimes(1)
      expect(chats.loadConversationAccess).toHaveBeenCalledWith(CHAT)
    }
  )

  it('keeps what it shows while the server cannot be reached', async () => {
    const { shared } = await open()
    api.live.mockResolvedValueOnce(state({ answer: answer() }))
    await nextLook()
    api.live.mockRejectedValue(new Error('network'))
    await nextLook()
    expect(shared.answer).not.toBeNull()
    expect(shared.active).toBe(true)
  })

  it('reads the names again when somebody new wrote, once', async () => {
    const { history } = await open()
    expect(api.members).toHaveBeenCalledTimes(1)
    api.live.mockResolvedValue(state({ mark: 'm2' }))
    onReload = () => (history.messages = [row(12, 77), row(13, BEN)])
    nextMark = 'm2'
    await nextLook()
    expect(api.members).toHaveBeenCalledTimes(2)
    api.live.mockResolvedValue(state({ mark: 'm3' }))
    nextMark = 'm3'
    await nextLook()
    expect(api.members).toHaveBeenCalledTimes(2)
  })

  it('records an answer that was asked for again when it is done', async () => {
    const { shared, history } = await open()
    shared.versions.set(8, { kind: 'again', previousId: 3, waits: true })
    api.live.mockResolvedValue(state({ mark: 'm2' }))
    nextMark = 'm2'
    onReload = () => {
      history.messages = [
        row(21, ANA, { role: 'assistant', people: ownPeople('assistant', ANA, 8) }),
      ]
    }
    await nextLook()
    expect(options.recordVersion).toHaveBeenCalledWith(
      expect.objectContaining({ kind: 'again', previousId: 3 }),
      21,
      CHAT
    )
    expect(shared.versions.size).toBe(0)
  })

  it('leaves nothing behind for the next chat', async () => {
    const { shared, chats } = await open()
    api.live.mockResolvedValueOnce(state({ answer: answer() }))
    await nextLook()
    chats.activeChatId = 6
    await flushPromises()
    expect(shared.active).toBe(false)
    expect(shared.answer).toBeNull()
    const looks = api.live.mock.calls.length
    await nextLook()
    expect(api.live).toHaveBeenCalledTimes(looks)
  })
})
