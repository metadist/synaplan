import { defineStore } from 'pinia'
import { computed, ref, watch } from 'vue'
import { useAuthStore } from '@/stores/auth'
import {
  fetchChatRun,
  fetchChatRunEvents,
  fetchChatRunMarks,
  fetchChatRuns,
  stopChatRun,
  type ChatRunView,
} from '@/services/api/chatRunApi'
import { applyRunEvent, emptyRunCard, isLive, type RunCardState } from '@/services/chat/run/runCard'

/** How often a run that works is read again. */
const FOLLOW_MS = 2000
/** A run that waits for the person changes only when they act. */
const WAITING_MS = 5000
/** The longest pause after reads that failed. */
const FOLLOW_MAX_MS = 15000
/** How often the marks are read while a run works or waits somewhere. */
const MARKS_MS = 20000
/** A chat's runs are not asked for again within this time. */
const CHAT_FRESH_MS = 5000

type RunBook = ReturnType<typeof createRunBook>

/** The cards, the message each one belongs to, and the chats with a run that works or waits. */
function createRunBook() {
  const cards = ref<Record<string, RunCardState>>({})
  /** The run a message of this page shows, by the message's local id (set while its stream is open). */
  const runOfLocalMessage = ref<Record<string, string>>({})
  const working = ref<Set<number>>(new Set())
  const needsYou = ref<Set<number>>(new Set())

  const runOfStoredMessage = computed(() => {
    const map = new Map<number, RunCardState>()
    for (const card of Object.values(cards.value)) {
      if (card.messageId !== null) map.set(card.messageId, card)
    }
    return map
  })

  function forMessage(localId: string, storedId: number | null | undefined): RunCardState | null {
    const followed = runOfLocalMessage.value[localId]
    if (followed !== undefined) return cards.value[followed] ?? null
    return storedId == null ? null : (runOfStoredMessage.value.get(storedId) ?? null)
  }

  function mark(card: RunCardState): void {
    if (card.chatId === null) return
    const move = (set: typeof working, on: boolean): void => {
      if (set.value.has(card.chatId as number) === on) return
      const next = new Set(set.value)
      if (on) next.add(card.chatId as number)
      else next.delete(card.chatId as number)
      set.value = next
    }
    move(working, card.status === 'queued' || card.status === 'running')
    move(needsYou, card.status === 'waiting_for_you')
  }

  function adopt(view: ChatRunView): RunCardState {
    const card = (cards.value[view.id] ??= emptyRunCard(view.id, view.startedAt * 1000))
    card.chatId = view.chatId
    card.messageId = view.messageId
    card.status = view.status
    card.steps = Math.max(card.steps, view.steps)
    card.startedAt = view.startedAt * 1000
    card.finishedAt = view.finishedAt === null ? null : view.finishedAt * 1000
    if (!isLive(card.status)) {
      card.activity = null
      card.stopping = false
    }
    return card
  }

  /** One `chat_run` frame of the chat stream, for the message that stream writes. */
  function ingestStream(
    localMessageId: string,
    chatId: number | undefined,
    metadata: Record<string, unknown>
  ): void {
    const id = metadata.run_id
    const event = metadata.event
    if (typeof id !== 'string' || id === '' || typeof event !== 'string') return
    const card = (cards.value[id] ??= emptyRunCard(id, Date.now()))
    if (chatId !== undefined) card.chatId ??= chatId
    runOfLocalMessage.value[localMessageId] = id
    applyRunEvent(card, { event, data: metadata }, Date.now())
    mark(card)
  }

  function clear(): void {
    cards.value = {}
    runOfLocalMessage.value = {}
    working.value = new Set()
    needsYou.value = new Set()
  }

  return { cards, working, needsYou, forMessage, mark, adopt, ingestStream, clear }
}

/** Shows the text a run wrote, when its chat is the open one and no stream writes there. */
async function refreshOpenChat(chatId: number | null): Promise<void> {
  if (chatId === null) return
  const [{ useChatsStore }, { useHistoryStore }] = await Promise.all([
    import('@/stores/chats'),
    import('@/stores/history'),
  ])
  const history = useHistoryStore()
  if (useChatsStore().activeChatId !== chatId || history.hasLiveStream()) return
  await history.loadMessages(chatId, 0, Math.max(50, history.messages.length), true)
}

/** Reads a run by its id: once for its plan, or again and again until it ends. */
function createRunFollower(book: RunBook) {
  const timers = new Map<string, ReturnType<typeof setTimeout>>()

  /** Reads what the run did since the last read. Returns false once it has ended or is gone. */
  async function read(id: string): Promise<boolean> {
    const card = book.cards.value[id]
    if (card === undefined) return false
    const rebuilt = card.cursor === 0
    const page = await fetchChatRunEvents(id, card.cursor)
    if (rebuilt) {
      // The stream gave no sequence numbers, so the log is read once from its start.
      card.plan = []
      card.summarized = false
    }
    for (const event of page.events) {
      card.cursor = Math.max(card.cursor, event.seq)
      if (event.event === 'text.delta') continue
      applyRunEvent(card, { event: event.event, data: event.data ?? {} }, Date.now())
    }
    card.status = page.status
    book.mark(card)
    if (isLive(card.status)) return true

    book.mark(book.adopt(await fetchChatRun(id)))
    await refreshOpenChat(card.chatId)
    return false
  }

  function unfollow(id: string): void {
    const timer = timers.get(id)
    if (timer !== undefined) clearTimeout(timer)
    timers.delete(id)
  }

  /** Keeps a run that has not ended up to date until it ends or {@link unfollow} is called. */
  function follow(id: string): void {
    if (timers.has(id)) return
    let failures = 0
    const tick = async (): Promise<void> => {
      let live: boolean
      try {
        live = await read(id)
        failures = 0
      } catch {
        failures += 1
        live = true
      }
      if (!timers.has(id)) return
      if (!live) {
        timers.delete(id)
        return
      }
      const pace = book.cards.value[id]?.status === 'waiting_for_you' ? WAITING_MS : FOLLOW_MS
      timers.set(id, setTimeout(tick, Math.min(FOLLOW_MAX_MS, pace * (1 + failures))))
    }
    timers.set(id, setTimeout(tick, 0))
  }

  /** The plan of a run that has ended, for the person who opens its card. */
  async function loadSteps(id: string): Promise<void> {
    const card = book.cards.value[id]
    if (card === undefined || card.cursor > 0 || isLive(card.status)) return
    await read(id)
  }

  function unfollowAll(): void {
    for (const id of [...timers.keys()]) unfollow(id)
  }

  return { follow, unfollow, loadSteps, unfollowAll }
}

/** Reads the chats in which a run works or waits, for the marks in the chat list. */
function createMarksWatch(book: RunBook) {
  let timer: ReturnType<typeof setTimeout> | null = null
  let watched = false

  async function loadMarks(): Promise<void> {
    const marks = await fetchChatRunMarks()
    book.working.value = new Set(marks.working)
    book.needsYou.value = new Set(marks.needsYou)
  }

  /** Reads the marks now and again for as long as a run works or waits somewhere. */
  function watchMarks(): void {
    if (watched || !useAuthStore().isAuthenticated) return
    watched = true
    const tick = async (): Promise<void> => {
      try {
        await loadMarks()
      } catch {
        // The marks are a hint; the next read brings them back.
      }
      if (!watched) return
      timer =
        book.working.value.size > 0 || book.needsYou.value.size > 0
          ? setTimeout(tick, MARKS_MS)
          : null
      if (timer === null) watched = false
    }
    void tick()
  }

  function stopWatching(): void {
    if (timer !== null) clearTimeout(timer)
    timer = null
    watched = false
  }

  return { loadMarks, watchMarks, stopWatching }
}

/**
 * The chat runs the signed-in person can see: one card per run, and the
 * chats in which a run works or waits for them.
 *
 * The chat stream follows a run only for a few minutes and never across a
 * reload. After that the run is read by its id until it ends, so a card
 * keeps moving in a tab that was reloaded or opened later.
 */
export const useChatRunsStore = defineStore('chatRuns', () => {
  const book = createRunBook()
  const follower = createRunFollower(book)
  const marks = createMarksWatch(book)
  const chatLoads = new Map<number, { at: number; pending: Promise<void> }>()

  /** Reads the runs of a chat, so its answers get their cards back after a reload. */
  function openChat(chatId: number): Promise<void> {
    if (!useAuthStore().isAuthenticated) return Promise.resolve()
    const known = chatLoads.get(chatId)
    if (known !== undefined && Date.now() - known.at < CHAT_FRESH_MS) return known.pending
    const pending = fetchChatRuns(chatId)
      .then((runs) => {
        for (const run of runs) book.mark(book.adopt(run))
      })
      .catch(() => {
        // Without its runs a chat still reads fine; the cards are missing, nothing else.
        chatLoads.delete(chatId)
      })
    chatLoads.set(chatId, { at: Date.now(), pending })
    return pending
  }

  /** The stored answers of a chat that one of its runs still writes. */
  async function unfinishedAnswers(chatId: number): Promise<number[]> {
    await openChat(chatId)
    return Object.values(book.cards.value)
      .filter((card) => card.chatId === chatId && isLive(card.status) && card.messageId !== null)
      .map((card) => card.messageId as number)
  }

  async function stop(id: string): Promise<void> {
    const card = book.cards.value[id]
    if (card === undefined || !isLive(card.status)) return
    card.stopping = true
    try {
      await stopChatRun(id)
    } catch (error) {
      card.stopping = false
      throw error
    }
  }

  function reset(): void {
    follower.unfollowAll()
    marks.stopWatching()
    chatLoads.clear()
    book.clear()
  }

  // Another account must never see the cards or marks of the one before it.
  watch(
    () => useAuthStore().user?.id,
    () => reset()
  )

  return {
    cards: book.cards,
    working: book.working,
    needsYou: book.needsYou,
    forMessage: book.forMessage,
    ingestStream: book.ingestStream,
    openChat,
    unfinishedAnswers,
    follow: follower.follow,
    unfollow: follower.unfollow,
    loadSteps: follower.loadSteps,
    stop,
    loadMarks: marks.loadMarks,
    watchMarks: marks.watchMarks,
    reset,
  }
})
