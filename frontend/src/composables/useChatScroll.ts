import { nextTick, onUnmounted, ref, watch, type Ref } from 'vue'
import { useJumpToBottom } from '@/composables/useJumpToBottom'
import { useChatsStore } from '@/stores/chats'
import { useHistoryStore, type Message, type Part } from '@/stores/history'
import { useSharedChatStore } from '@/stores/sharedChat'

// Optical breathing room kept below the container's top edge once a long
// streaming message gets pinned there.
const STREAM_TOP_GAP = 12

// Scroll events after a resize pin arrive a frame late; inside this window they
// are taken as programmatic (see pinAfterResize).
const RESIZE_PIN_GRACE_MS = 200

// The reader counts as being at the bottom within this distance of it.
const AT_BOTTOM_PX = 50

function isAtBottom(root: HTMLElement): boolean {
  return Math.abs(root.scrollHeight - root.clientHeight - root.scrollTop) < AT_BOTTOM_PX
}

interface ScrollState {
  container: Ref<HTMLElement | null>
  // No message yet: the area shows the welcome of an empty chat.
  isEmpty: () => boolean
  autoScroll: Ref<boolean>
  // While streaming we pin the start of the answer to the top once it grows
  // past the viewport. If the user deliberately scrolls to the very bottom,
  // switch to following the bottom instead (so the freshest text stays
  // visible). Reset to pin mode whenever a new message is sent.
  stickToBottom: boolean
  // The scrollTop value we last set programmatically, so a scroll event can
  // tell our own scroll adjustments apart from genuine user scrolling.
  expectedScrollTop: number
  // The height of the list when it was last put at its end.
  heightAtEnd: number
  // A jump to a quoted or linked message scrolls on its own; the scroll
  // handler stays out.
  focusScroll: boolean
  lastResizePinAt: number
  // The chat was just opened at its newest message and nobody has touched it:
  // a picture that arrives late must not push that message out of view.
  justOpened: boolean
}

function newScrollState(container: Ref<HTMLElement | null>, isEmpty: () => boolean): ScrollState {
  return {
    container,
    isEmpty,
    autoScroll: ref(true),
    stickToBottom: false,
    expectedScrollTop: 0,
    heightAtEnd: 0,
    focusScroll: false,
    lastResizePinAt: 0,
    justOpened: false,
  }
}

/** Puts the list at its end and notes where that is, for the scroll handler. */
function putAtEnd(state: ScrollState, root: HTMLElement): void {
  root.scrollTop = root.scrollHeight
  // Read the clamped value back so the scroll guard recognises this as a
  // programmatic scroll.
  state.expectedScrollTop = root.scrollTop
  state.heightAtEnd = root.scrollHeight
}

/** `force` is the opening of a chat; without it only a reader who follows is moved. */
function scrollToEnd(state: ScrollState, force: boolean): void {
  if ((!force && !state.autoScroll.value) || !state.container.value) return
  nextTick(() => {
    const root = state.container.value
    if (!root) return
    if (state.isEmpty()) {
      // An empty chat has no newest message: its welcome is read from the top.
      root.scrollTop = 0
      state.expectedScrollTop = 0
    } else {
      putAtEnd(state, root)
    }
    state.autoScroll.value = true
    if (force) state.justOpened = true
  })
}

// Follow a growing streaming message, but stop scrolling once its top edge
// reaches the top of the container. Computed purely from measured DOM offsets
// so it behaves identically on small and large screens.
function followStreaming(state: ScrollState): void {
  state.justOpened = false
  if (!state.autoScroll.value || !state.container.value) return
  nextTick(() => {
    const root = state.container.value
    if (!root) return
    const bottomMax = root.scrollHeight - root.clientHeight
    let target = bottomMax
    // The streaming assistant message is always the last rendered message
    // (the input is locked while streaming, so nothing can be appended after
    // it). We measure that node directly instead of relying on attribute
    // fallthrough, which ChatMessage does not forward to its root element.
    const messageEls = root.querySelectorAll<HTMLElement>('[data-testid="message-container"]')
    const el = messageEls[messageEls.length - 1]
    // When the user has scrolled to the bottom, keep following the bottom
    // instead of pinning the start to the top.
    if (!state.stickToBottom && el) {
      const messageTop =
        el.getBoundingClientRect().top - root.getBoundingClientRect().top + root.scrollTop
      // Short message: bottomMax wins (keep following the end). Once the
      // message grows past the viewport, messageTop stays fixed and wins the
      // min(), pinning the start at the top edge.
      target = Math.min(bottomMax, Math.max(0, messageTop - STREAM_TOP_GAP))
    }
    root.scrollTop = target
    state.expectedScrollTop = root.scrollTop
  })
}

// Distinguish our own programmatic scrolls (including the pinned position that
// is NOT at the bottom) from real user scrolling. Only the latter may toggle
// auto-follow off/on.
function noteUserScroll(state: ScrollState, root: HTMLElement): void {
  // A picture above the view that takes its real size makes the browser scroll
  // along, before pinAfterGrowth hears of the new height.
  const isAnchored = state.justOpened && root.scrollHeight !== state.heightAtEnd
  const isProgrammatic =
    isAnchored ||
    Math.abs(root.scrollTop - state.expectedScrollTop) <= 1 ||
    Date.now() - state.lastResizePinAt < RESIZE_PIN_GRACE_MS
  if (isProgrammatic) return
  state.justOpened = false
  const atBottom = isAtBottom(root)
  state.autoScroll.value = atBottom
  // Scrolling to the very bottom opts into bottom-following; scrolling up
  // (anywhere above the bottom) leaves pin mode for the next stream.
  state.stickToBottom = atBottom
}

// Near the top, load the older messages and keep the reader where they were.
async function loadOlderAtTop(
  state: ScrollState,
  loadOlder: () => Promise<void> | null
): Promise<void> {
  const root = state.container.value
  if (!root || root.scrollTop >= 100) return
  const { scrollTop, scrollHeight } = root
  const loading = loadOlder()
  if (loading === null) return
  await loading
  await nextTick()
  const after = state.container.value
  if (!after) return
  after.scrollTop = after.scrollHeight - scrollHeight + scrollTop
  // Keep the guard in sync so this position restore is recognised as a
  // programmatic scroll and does not toggle autoScroll/stickToBottom.
  state.expectedScrollTop = after.scrollTop
}

// Keep the newest message right above the composer while the message area
// changes height: a mobile browser shrinking the viewport for its keyboard, the
// native shell taking the keyboard's overlap off the content column on every
// frame (shrink model, style.css), a rotation. Observing the container itself
// covers all of them with one signal, in the frame the height changed. While
// streaming the pin behaviour stays intact instead of jumping to the bottom.
//
// The scroll events those pins produce arrive a frame late. By then the next
// keyboard frame has shrunk the container again, so the event's scrollTop no
// longer equals the value last set and the scroll handler would read a user
// scroll that "left the bottom" and drop auto-follow for good. Scroll events
// inside RESIZE_PIN_GRACE_MS after a resize pin are therefore taken as
// programmatic.
function pinAfterResize(state: ScrollState, streaming: boolean): void {
  const root = state.container.value
  // An empty chat is read from the top: its welcome has no newest message to follow.
  if (!state.autoScroll.value || !root || state.isEmpty()) return
  state.lastResizePinAt = Date.now()
  if (streaming) {
    followStreaming(state)
    return
  }
  putAtEnd(state, root)
}

// The messages of a chat that was just opened grew: a picture took its real
// size, a diagram was drawn. Later growth is the reader's own doing (a section
// they opened) or a new turn, and both stay where they are.
function pinAfterGrowth(state: ScrollState, streaming: boolean): void {
  const root = state.container.value
  if (!root || !state.justOpened || streaming || state.isEmpty()) return
  putAtEnd(state, root)
}

// What a reader does first in the messages of an opened chat.
const READER_EVENTS = ['pointerdown', 'wheel', 'keydown'] as const

/**
 * Watches the height of the area and of the messages in it, until the owner
 * unmounts: a change of either sends no scroll event of its own.
 */
function watchHeights(state: ScrollState, isStreaming: () => boolean, onChange: () => void): void {
  if (typeof ResizeObserver === 'undefined') return
  const area = new ResizeObserver(() => {
    pinAfterResize(state, isStreaming())
    onChange()
  })
  const messages = new ResizeObserver(() => {
    pinAfterGrowth(state, isStreaming())
    onChange()
  })
  const onReader = () => {
    state.justOpened = false
  }
  // The container is conditional (provider setup replaces it), so follow the ref.
  watch(
    state.container,
    (root, previous) => {
      area.disconnect()
      messages.disconnect()
      for (const name of READER_EVENTS) {
        previous?.removeEventListener(name, onReader)
        root?.addEventListener(name, onReader, { passive: true })
      }
      if (!root) return
      area.observe(root)
      if (root.firstElementChild) messages.observe(root.firstElementChild)
    },
    { immediate: true }
  )
  onUnmounted(() => {
    area.disconnect()
    messages.disconnect()
  })
}

/** The characters of the streaming answer: grows while it streams, 0 without one. */
function streamingLength(messages: Message[]): number {
  const streaming = messages.find((m) => m.isStreaming)
  if (!streaming) return 0
  return partsLength(streaming.parts)
}

function partsLength(parts: Part[]): number {
  let total = 0
  for (const p of parts) {
    if ((p.type === 'text' || p.type === 'thinking') && p.content) {
      total += p.content.length
    }
  }
  return total
}

/** Follows new messages and a growing answer, the reader's own or one read along. */
function followAnswers(state: ScrollState, onHeight: () => void): void {
  const historyStore = useHistoryStore()
  const shared = useSharedChatStore()
  const isStreaming = () => historyStore.messages.some((m) => m.isStreaming)
  watchHeights(state, () => shared.answer !== null || isStreaming(), onHeight)

  // Two targeted watchers instead of one deep one, which fired on every
  // streaming chunk and memory update and made the container thrash: a new
  // message scrolls once; a growing answer is followed, at most once per frame
  // because `renderStreamingContent` is throttled via requestAnimationFrame.
  watch(
    () => historyStore.messages.length + (shared.answer ? 1 : 0),
    () => scrollToEnd(state, false)
  )
  watch(
    () =>
      streamingLength(historyStore.messages) +
      (shared.answer ? partsLength(shared.answer.parts) : 0),
    () => followStreaming(state)
  )
  // Several people write here, and an answer is done: the finished message takes
  // the place of the words read along, or the reader's own answer that had to
  // wait gets its footer. The count stays the same, but the list grows.
  watch(
    () => shared.answer === null && !(shared.active && isStreaming()),
    (finished) => finished && followStreaming(state)
  )
}

/**
 * How the message list of a chat scrolls: it follows new messages and a
 * growing answer, leaves a reader who scrolled up where they are, loads older
 * messages at the top, and keeps the newest message above the composer when
 * the area changes height.
 */
export function useChatScroll(container: Ref<HTMLElement | null>) {
  const historyStore = useHistoryStore()
  const chatsStore = useChatsStore()
  const state = newScrollState(container, () => historyStore.messages.length === 0)

  const {
    showJumpToBottom,
    jumpToBottom: startJump,
    noteScroll,
    noteResize,
  } = useJumpToBottom(container)
  const jumpToBottom = () => {
    if (!startJump()) return
    state.autoScroll.value = true
    state.stickToBottom = true
  }

  const loadOlder = (): Promise<void> | null => {
    const chatId = chatsStore.activeChatId
    if (!historyStore.hasMoreMessages || historyStore.isLoadingMessages || !chatId) return null
    return historyStore.loadMoreMessages(chatId)
  }

  const handleScroll = async () => {
    const root = container.value
    if (!root) return
    const jump = noteScroll(root.scrollTop, root.scrollHeight, root.clientHeight)
    if (jump === 'arrived') {
      state.expectedScrollTop = root.scrollTop
      state.autoScroll.value = true
      state.stickToBottom = true
      return
    }
    if (jump === 'consume' || state.focusScroll) return
    noteUserScroll(state, root)
    await loadOlderAtTop(state, loadOlder)
  }

  followAnswers(state, () => noteResize(state.autoScroll.value))

  return {
    showJumpToBottom,
    jumpToBottom,
    scrollToBottom: (force = false) => scrollToEnd(state, force),
    handleScroll,
    /** A new turn starts: follow it, pinning the start of its answer. */
    startTurn: () => {
      state.autoScroll.value = true
      state.stickToBottom = false
      state.justOpened = false
    },
    /**
     * A cut-off answer is continued: the new text arrives at its end, so its
     * start is not pinned to the top again. A reader at the bottom follows
     * the new text; a reader further up stays where they are.
     */
    followContinuedAnswer: () => {
      const root = state.container.value
      const atBottom = root !== null && isAtBottom(root)
      state.autoScroll.value = atBottom
      state.stickToBottom = atBottom
      state.justOpened = false
    },
    /** A jump to one message is about to scroll the list. */
    beforeFocusScroll: () => {
      state.focusScroll = true
      state.justOpened = false
    },
    /** The jump landed: stay on that message instead of following the bottom. */
    afterFocusScroll: () => {
      if (container.value) state.expectedScrollTop = container.value.scrollTop
      state.autoScroll.value = false
      state.stickToBottom = false
      state.focusScroll = false
    },
  }
}
