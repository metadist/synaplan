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
  el.append(document.createElement('div'))
  const box = { top: 0, height, client }
  Object.defineProperty(el, 'clientHeight', { get: () => box.client })
  Object.defineProperty(el, 'scrollHeight', { get: () => box.height })
  Object.defineProperty(el, 'scrollTop', {
    get: () => box.top,
    set: (value: number) => {
      box.top = Math.max(0, Math.min(value, box.height - box.client))
    },
  })
  return { el, box }
}

/** Every observer the scroll area started, to report a new size by hand. */
const observers: { seen: Set<Element>; report: () => void }[] = []

class FakeResizeObserver {
  seen = new Set<Element>()
  report: () => void
  constructor(callback: () => void) {
    this.report = callback
    observers.push(this)
  }
  observe(el: Element) {
    this.seen.add(el)
  }
  disconnect() {
    this.seen.clear()
  }
}

/** The element took a new height: whoever watches it hears of it. */
function resized(el: Element) {
  for (const observer of observers) if (observer.seen.has(el)) observer.report()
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
  observers.length = 0
  vi.stubGlobal('ResizeObserver', FakeResizeObserver)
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
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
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

  it('keeps a reader at the start of a long answer read along when the area gets smaller', async () => {
    const { el, box } = scrollArea(1000)
    useScroll(el)
    await addMessage()
    const answer = document.createElement('div')
    answer.dataset.testid = 'message-container'
    answer.getBoundingClientRect = () => ({ top: 500 - box.top }) as DOMRect
    el.append(answer)
    box.height = 2000
    shared.store!.answer = { parts: [{ type: 'text', content: 'Two metres' }] }
    await nextTick()
    await nextTick()
    const start = box.top
    expect(start).toBeLessThan(500)

    box.client = 300
    resized(el)
    await nextTick()
    expect(box.top).toBe(start)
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

  /** A chat with one message, opened at its end; `grow` lets its content grow. */
  async function openedChat() {
    const area = scrollArea(1000)
    const api = useScroll(area.el)
    history.store!.messages.push({ id: 'a', parts: [] })
    api.scrollToBottom(true)
    await nextTick()
    const grow = (by: number) => {
      area.box.height += by
      resized(area.el.firstElementChild!)
    }
    return { ...area, api, grow }
  }

  it('stays at the newest message of an opened chat when a picture arrives late', async () => {
    const { box, grow } = await openedChat()
    expect(box.top).toBe(600)

    grow(300)
    expect(box.top).toBe(900)
    grow(300)
    expect(box.top).toBe(1200)
  })

  it('does not take the browser holding its place for the reader leaving the end', async () => {
    const { el, box, api } = await openedChat()

    // A picture above the view grew: the browser scrolls along by part of it.
    box.height += 300
    await userScrollsTo(api, box, 700)
    resized(el.firstElementChild!)

    expect(box.top).toBe(900)
  })

  it('does not pull a reader back who scrolled up right after a late picture', async () => {
    const { el, box, api, grow } = await openedChat()
    grow(300)

    el.dispatchEvent(new Event('wheel'))
    await userScrollsTo(api, box, 400)
    // The composer grows by a line.
    box.client = 380
    resized(el)

    expect(box.top).toBe(400)
  })

  it('lets a reader leave the end of an opened chat without touching it', async () => {
    const { box, api, grow } = await openedChat()

    // The search of the browser scrolls without an event in the messages.
    await userScrollsTo(api, box, 200)
    grow(300)

    expect(box.top).toBe(200)
  })

  it.each(['pointerdown', 'wheel', 'keydown'])(
    'leaves the list where it is when it grows after the first %s of the reader',
    async (name) => {
      const { el, box, grow } = await openedChat()

      el.dispatchEvent(new Event(name))
      grow(300)

      expect(box.top).toBe(600)
    }
  )

  it('leaves the list where it is when it grows in a new turn', async () => {
    const { box, api, grow } = await openedChat()

    api.startTurn()
    grow(300)

    expect(box.top).toBe(600)
  })

  it('does not pull a running answer it opened on to its end once it is done', async () => {
    const { box, grow } = await openedChat()
    const answer = reactive({
      id: 'b',
      isStreaming: true,
      parts: [{ type: 'text', content: 'The answer' }],
    })
    history.store!.messages.push(answer)
    await nextTick()
    await nextTick()

    answer.isStreaming = false
    await nextTick()
    await nextTick()
    const place = box.top
    grow(300)

    expect(box.top).toBe(place)
  })

  it('shows an empty chat from the top while its welcome grows', async () => {
    const { el, box } = scrollArea(1000)
    const api = useScroll(el)
    api.scrollToBottom(true)
    await nextTick()

    box.height += 300
    resized(el.firstElementChild!)

    expect(box.top).toBe(0)
  })

  it('leaves an empty chat at the top when the keyboard takes a part of it', async () => {
    const { el, box } = scrollArea(739, 565)
    const api = useScroll(el)
    api.scrollToBottom(true)
    await nextTick()

    for (const client of [235, 565]) {
      box.client = client
      resized(el)
      expect(box.top).toBe(0)
    }
  })

  it('takes the button to the end away once the area shows the whole chat', async () => {
    const { el, box, api } = await openedChat()
    await userScrollsTo(api, box, 0)
    expect(api.showJumpToBottom.value).toBe(true)

    box.client = 900
    resized(el)
    expect(api.showJumpToBottom.value).toBe(true)

    box.client = 1000
    resized(el)
    expect(api.showJumpToBottom.value).toBe(false)
  })

  it('shows the button to the end again once there is more below the reader', async () => {
    const { el, box, api } = await openedChat()
    await userScrollsTo(api, box, 0)
    box.client = 1000
    resized(el)
    expect(api.showJumpToBottom.value).toBe(false)

    box.client = 400
    resized(el)
    expect(api.showJumpToBottom.value).toBe(true)
  })

  it('shows no button to the end for an answer that grows below its pinned start', async () => {
    const { box, api, grow } = await openedChat()

    api.startTurn()
    grow(500)

    expect(box.top).toBe(600)
    expect(api.showJumpToBottom.value).toBe(false)
  })

  it('keeps the button to the end while the chat is hidden', async () => {
    const { el, box, api } = await openedChat()
    await userScrollsTo(api, box, 0)

    Object.assign(box, { height: 0, client: 0 })
    resized(el)

    expect(api.showJumpToBottom.value).toBe(true)
  })

  it('takes the button to the end away once the chat gets short enough', async () => {
    const { box, api, grow } = await openedChat()
    await userScrollsTo(api, box, 0)

    grow(-600)

    expect(api.showJumpToBottom.value).toBe(false)
  })
})
