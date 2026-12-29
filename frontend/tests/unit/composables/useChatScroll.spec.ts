import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, nextTick, reactive, ref } from 'vue'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { useChatScroll } from '@/composables/useChatScroll'

const history = vi.hoisted(() => ({
  store: null as null | {
    messages: { id: string; isStreaming?: boolean; parts: unknown[] }[]
    hasMoreMessages: boolean
    isLoadingMessages: boolean
    loadMoreMessages: (chatId: number) => Promise<void>
  },
}))
vi.mock('@/stores/history', () => ({ useHistoryStore: () => history.store }))
const shared = vi.hoisted(() => ({
  store: null as null | {
    active?: boolean
    answer: null | { parts: { type: string; content: string }[] }
  },
}))
vi.mock('@/stores/sharedChat', () => ({ useSharedChatStore: () => shared.store }))
vi.mock('@/stores/chats', () => ({ useChatsStore: () => ({ activeChatId: 5 }) }))

/** A scroll area whose height the test sets: jsdom lays nothing out. */
function scrollArea(height: number, client = 400) {
  const el = document.createElement('div')
  const box = { top: 0, height }
  Object.defineProperty(el, 'clientHeight', { get: () => client })
  Object.defineProperty(el, 'scrollHeight', { get: () => box.height })
  Object.defineProperty(el, 'scrollTop', {
    get: () => box.top,
    set: (value: number) => {
      box.top = Math.max(0, Math.min(value, box.height - client))
    },
  })
  return { el, box }
}

let wrapper: VueWrapper | null = null

function useScroll(el: HTMLElement) {
  let api!: ReturnType<typeof useChatScroll>
  wrapper = mount(
    defineComponent({
      setup() {
        api = useChatScroll(ref(el))
        return () => h('div')
      },
    })
  )
  return api
}

/** The reader scrolls to a place of their own. */
async function userScrollsTo(
  api: ReturnType<typeof useChatScroll>,
  box: { top: number },
  top: number
) {
  box.top = top
  await api.handleScroll()
}

async function addMessage() {
  history.store!.messages.push({ id: `m${history.store!.messages.length}`, parts: [] })
  await nextTick()
  await nextTick()
}

beforeEach(() => {
  shared.store = reactive({ answer: null })
  history.store = reactive({
    messages: [],
    hasMoreMessages: false,
    isLoadingMessages: false,
    loadMoreMessages: vi.fn(async () => undefined),
  })
})

afterEach(() => {
  wrapper?.unmount()
  wrapper = null
})

describe('useChatScroll', () => {
  it('follows a new message to the bottom', async () => {
    const { el, box } = scrollArea(1000)
    useScroll(el)

    await addMessage()

    expect(box.top).toBe(600)
  })

  it('leaves a reader who scrolled up where they are until forced', async () => {
    const { el, box } = scrollArea(1000)
    const api = useScroll(el)
    await userScrollsTo(api, box, 300)

    await addMessage()
    expect(box.top).toBe(300)

    api.scrollToBottom(true)
    await nextTick()
    expect(box.top).toBe(600)
  })

  it('shows an empty chat from the top of its welcome and follows its first message', async () => {
    const { el, box } = scrollArea(1000)
    const api = useScroll(el)
    await userScrollsTo(api, box, 300)

    api.scrollToBottom(true)
    await nextTick()
    expect(box.top).toBe(0)

    await addMessage()
    expect(box.top).toBe(600)
  })

  it('follows again once the reader sends a new turn', async () => {
    const { el, box } = scrollArea(1000)
    const api = useScroll(el)
    await userScrollsTo(api, box, 300)

    api.startTurn()
    await addMessage()

    expect(box.top).toBe(600)
  })

  /** A long answer that was cut off, with the reader at the bottom of the list. */
  async function cutOffAnswer(api: ReturnType<typeof useScroll>, box: { height: number }) {
    const answer = reactive({
      id: 'a',
      isStreaming: false,
      parts: [{ type: 'text', content: 'The first part' }],
    })
    history.store!.messages.push(answer)
    await nextTick()
    await nextTick()

    return async () => {
      api.followContinuedAnswer()
      answer.isStreaming = true
      answer.parts[0].content += ' and the rest of it'
      box.height += 400
      await nextTick()
      await nextTick()
    }
  }

  it('follows the new text of a continued answer for a reader at the bottom', async () => {
    const { el, box } = scrollArea(3000)
    const api = useScroll(el)
    const continueIt = await cutOffAnswer(api, box)
    expect(box.top).toBe(2600)

    await continueIt()

    expect(box.top).toBe(3000)
  })

  it('leaves a reader further up where they are while a continued answer grows', async () => {
    const { el, box } = scrollArea(3000)
    const api = useScroll(el)
    const continueIt = await cutOffAnswer(api, box)
    await userScrollsTo(api, box, 1200)

    await continueIt()

    expect(box.top).toBe(1200)
  })

  it('loads older messages at the top and keeps the reader on the same message', async () => {
    const { el, box } = scrollArea(1000)
    const api = useScroll(el)
    history.store!.hasMoreMessages = true
    history.store!.loadMoreMessages = vi.fn(async () => {
      box.height = 1500
    })

    await userScrollsTo(api, box, 40)
    await flushPromises()

    expect(history.store!.loadMoreMessages).toHaveBeenCalledWith(5)
    expect(box.top).toBe(540)
  })

  it('loads nothing while older messages are already loading', async () => {
    const { el, box } = scrollArea(1000)
    const api = useScroll(el)
    history.store!.hasMoreMessages = true
    history.store!.isLoadingMessages = true

    await userScrollsTo(api, box, 40)

    expect(history.store!.loadMoreMessages).not.toHaveBeenCalled()
  })

  it('stays out of a jump to a linked message and stays on it afterwards', async () => {
    const { el, box } = scrollArea(1000)
    const api = useScroll(el)
    history.store!.hasMoreMessages = true

    api.beforeFocusScroll()
    await userScrollsTo(api, box, 20)
    expect(history.store!.loadMoreMessages).not.toHaveBeenCalled()

    api.afterFocusScroll()
    await addMessage()
    expect(box.top).toBe(20)
  })

  it('follows the answer somebody else is getting, word by word', async () => {
    const { el, box } = scrollArea(1000)
    useScroll(el)
    await addMessage()
    expect(box.top).toBe(600)
    box.height = 1200
    shared.store!.answer = { parts: [{ type: 'text', content: 'Two' }] }
    await nextTick()
    await nextTick()
    expect(box.top).toBe(800)
    box.height = 1300
    shared.store!.answer = { parts: [{ type: 'text', content: 'Two metres' }] }
    await nextTick()
    await nextTick()
    expect(box.top).toBe(900)
  })

  it('shows the end of an answer once the finished message replaces it', async () => {
    const { el, box } = scrollArea(1000)
    const api = useScroll(el)
    await addMessage()
    const replaced = async (height: number) => {
      shared.store!.answer = { parts: [{ type: 'text', content: 'Two' }] }
      await nextTick()
      await nextTick()
      box.height = height
      shared.store!.answer = null
      await addMessage()
    }
    await replaced(1080)
    expect(box.top).toBe(680)

    await userScrollsTo(api, box, 200)
    await replaced(1200)
    expect(box.top).toBe(200)
  })

  it('shows the footer of the own answer that had to wait', async () => {
    const { el, box } = scrollArea(1000)
    shared.store!.active = true
    useScroll(el)
    await addMessage()
    history.store!.messages[0].isStreaming = true
    await nextTick()
    await nextTick()
    box.height = 1074
    history.store!.messages[0].isStreaming = false
    await nextTick()
    await nextTick()
    expect(box.top).toBe(674)
  })
})
