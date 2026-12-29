import { defineStore } from 'pinia'
import { computed, ref, watch, type Ref } from 'vue'
import { useAuthStore } from '@/stores/auth'
import {
  fetchChatRunMarks,
  fetchChatRuns,
  type ChatRunAnswer,
  type ChatRunView,
} from '@/services/api/chatRunApi'
import { fetchGuestRuns } from '@/services/api/guestRunApi'
import { ApiError } from '@/services/api/httpClient'
import {
  guestSession,
  incognitoSessionRuns,
  runSource,
  showIncognitoAnswer,
} from '@/services/chat/run/runSource'
import {
  applyRunEvent,
  emptyRunCard,
  isLive,
  makesMedia,
  needsPerson,
  waitReasonFrom,
  type RunCardState,
} from '@/services/chat/run/runCard'
import { addStep, stepFrom } from '@/services/chat/run/runSteps'

/** How often a run that works is read again. */
const FOLLOW_MS = 2000
/** A run that waits for the person changes only when they act. */
const WAITING_MS = 5000
/** The longest pause after reads that failed. */
const FOLLOW_MAX_MS = 15000
/** How often an incognito run that reported its end is read again for its last state. */
const ENDED_READ_TRIES = 8
/** How often the marks are read while a run works or waits somewhere. */
const MARKS_MS = 20000
/** How often, and how many times, an ended run is asked for until the server stored its end. */
const SETTLE_MS = 800
const SETTLE_TRIES = 5
/** A chat's runs are not asked for again within this time. */
const CHAT_FRESH_MS = 5000

type RunBook = ReturnType<typeof createRunBook>

/** One event of a run, for its state and for its trail. Without a seq the trail cannot place it. */
function take(
  card: RunCardState,
  seq: number | null,
  event: string,
  data: Record<string, unknown>
): void {
  applyRunEvent(card, { event, data, seq }, Date.now())
  if (seq === null) return
  const step = stepFrom(seq, event, data)
  if (step !== null) addStep(card.trail, step)
}

/** The chats with a run that works, and those with one that waits for the person. */
function createChatMarks() {
  const working = ref<Set<number>>(new Set())
  const needsYou = ref<Set<number>>(new Set())

  function mark(card: RunCardState): void {
    if (card.chatId === null) return
    const move = (set: typeof working, on: boolean): void => {
      if (set.value.has(card.chatId as number) === on) return
      const next = new Set(set.value)
      if (on) next.add(card.chatId as number)
      else next.delete(card.chatId as number)
      set.value = next
    }
    move(working, card.status === 'queued' || card.status === 'running' || makesMedia(card))
    move(needsYou, needsPerson(card))
  }

  function clear(): void {
    working.value = new Set()
    needsYou.value = new Set()
  }

  return { working, needsYou, mark, clear }
}

/** The runs of this tab's incognito chat: they are read through its session, never by their id alone. */
function createIncognitoRuns(
  cards: Ref<Record<string, RunCardState>>,
  runOfLocalMessage: Ref<Record<string, string>>
) {
  const ids = new Set<string>()

  /** The incognito runs the page's answers show, by the answer's local id: what a reload needs back. */
  function ofMessages(): Record<string, string> {
    return Object.fromEntries(
      Object.entries(runOfLocalMessage.value).filter(([, id]) => ids.has(id))
    )
  }

  /** Forgets the incognito chat: its cards and which answer showed which run. */
  function drop(): void {
    for (const id of ids) delete cards.value[id]
    for (const [local, id] of Object.entries(runOfLocalMessage.value)) {
      if (ids.has(id)) delete runOfLocalMessage.value[local]
    }
    ids.clear()
  }

  return { ids, ofMessages, drop }
}

/** The cards, the message each one belongs to, and the chats with a run that works or waits. */
function createRunBook() {
  const cards = ref<Record<string, RunCardState>>({})
  /** The run a message of this page shows, by the message's local id (set while its stream is open). */
  const runOfLocalMessage = ref<Record<string, string>>({})
  const chats = createChatMarks()
  const incognito = createIncognitoRuns(cards, runOfLocalMessage)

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

  function adopt(view: ChatRunView): RunCardState {
    const card = (cards.value[view.id] ??= emptyRunCard(view.id, view.startedAt * 1000))
    card.chatId = view.chatId
    card.messageId = view.messageId
    card.status = view.status
    card.steps = Math.max(card.steps, view.steps)
    card.startedAt = view.startedAt * 1000
    card.finishedAt = view.finishedAt === null ? null : view.finishedAt * 1000
    card.waitReason = card.status === 'waiting_for_you' ? waitReasonFrom(view.waitReason) : null
    card.questions = view.questions ?? null
    card.continuable = view.continuable
    // A page loaded while the run stops shows it stopping; a run that ended stops no more.
    card.stopping = isLive(card.status) && (card.stopping || view.stopping === true)
    return card
  }

  /** A run that went on in a new one: its answer, and the page's message, now belong to that run. */
  function handOver(from: string, to: ChatRunView): RunCardState {
    const old = cards.value[from]
    if (old !== undefined) {
      old.messageId = null
      old.continuable = false
    }
    for (const [local, id] of Object.entries(runOfLocalMessage.value)) {
      if (id === from) runOfLocalMessage.value[local] = to.id
    }
    if (incognito.ids.has(from)) incognito.ids.add(to.id)
    const card = adopt(to)
    card.tookOver = true
    return card
  }

  /** One `chat_run` frame of the chat stream, for the message that stream writes. */
  function ingestStream(
    localMessageId: string,
    chatId: number | undefined,
    metadata: Record<string, unknown>,
    inIncognito = false
  ): void {
    const id = metadata.run_id
    const event = metadata.event
    if (typeof id !== 'string' || id === '' || typeof event !== 'string') return
    if (inIncognito) incognito.ids.add(id)
    const card = (cards.value[id] ??= emptyRunCard(id, Date.now()))
    if (chatId !== undefined) card.chatId ??= chatId
    runOfLocalMessage.value[localMessageId] = id
    take(card, typeof metadata.seq === 'number' ? metadata.seq : null, event, metadata)
    chats.mark(card)
  }

  function clear(): void {
    incognito.ids.clear()
    cards.value = {}
    runOfLocalMessage.value = {}
    chats.clear()
  }

  return {
    cards,
    runOfLocalMessage,
    working: chats.working,
    needsYou: chats.needsYou,
    incognito,
    forMessage,
    mark: chats.mark,
    adopt,
    handOver,
    take,
    ingestStream,
    clear,
  }
}

/** Shows the text a run wrote, when its chat is the open one and no stream writes there. */
async function refreshOpenChat(chatId: number | null): Promise<void> {
  if (chatId === null) return
  if (guestSession() !== null) {
    await refreshGuestChat(chatId)
    return
  }
  const [{ useChatsStore }, { useHistoryStore }, { useUsageTaximeterStore }] = await Promise.all([
    import('@/stores/chats'),
    import('@/stores/history'),
    import('@/stores/usageTaximeter'),
  ])
  const history = useHistoryStore()
  if (useChatsStore().activeChatId !== chatId || history.hasLiveStream()) return
  await history.loadMessages(chatId, 0, Math.max(50, history.messages.length), true)
  // A run that asked before it spoke names its chat only now.
  void import('@/services/chat/titleAfterRun')
    .then((m) => m.readTitleAfterRun(chatId))
    .catch(() => undefined)
  // The run was billed after its stream had closed: no `complete` event brings its cost.
  const taximeter = useUsageTaximeterStore()
  if (!taximeter.active) return
  taximeter.seedFromHistory(history.messages)
  void taximeter.loadSummary()
}

/** The guest's one chat, read again through the guest's session. */
async function refreshGuestChat(chatId: number): Promise<void> {
  const [{ useGuestStore }, { useHistoryStore }, { mapApiMessageRow }] = await Promise.all([
    import('@/stores/guest'),
    import('@/stores/history'),
    import('@/utils/messageMapper'),
  ])
  const guest = useGuestStore()
  const history = useHistoryStore()
  if (guest.chatId !== chatId || history.hasLiveStream()) return
  const rows = await guest.loadMessages()
  // An empty answer is a read that failed: the chat keeps what it shows.
  if (rows.length === 0 || guest.chatId !== chatId || history.hasLiveStream()) return
  history.messages.splice(0, history.messages.length, ...rows.map(mapApiMessageRow))
}

/** Reads what a run did since the last read. Returns false once it has ended or is gone. */
async function readRunEvents(book: RunBook, id: string): Promise<boolean> {
  const card = book.cards.value[id]
  if (card === undefined) return false
  const source = runSource(book.incognito.ids.has(id))
  const page = await source.events(id, card.cursor)
  for (const event of page.events) {
    card.cursor = Math.max(card.cursor, event.seq)
    if (event.event === 'text.delta') continue
    book.take(card, event.seq, event.event, event.data ?? {})
  }
  card.status = page.status
  book.mark(card)
  if (isLive(card.status)) return true
  // The log was read from its start to the run's end: nothing is missing.
  card.trailComplete = true

  const view = await source.show(id)
  book.mark(book.adopt(view))
  if (book.incognito.ids.has(id)) {
    await showIncognitoAnswer(book.runOfLocalMessage.value, view)
  } else {
    await refreshOpenChat(card.chatId)
  }
  return false
}

/**
 * The steps a run that has ended kept. They outlive the event log, so the
 * chat shows them for as long as the chat exists.
 */
function createStepLoader(book: RunBook): (id: string) => Promise<void> {
  const loading = new Map<string, Promise<void>>()
  return (id: string): Promise<void> => {
    const card = book.cards.value[id]
    if (card === undefined || card.trailComplete || isLive(card.status)) return Promise.resolve()
    const known = loading.get(id)
    if (known !== undefined) return known
    const pending = runSource(book.incognito.ids.has(id))
      .steps(id)
      .then((kept) => {
        for (const step of kept.steps) book.take(card, step.seq, step.event, step.data ?? {})
        card.trailComplete = true
      })
      .finally(() => loading.delete(id))
    loading.set(id, pending)
    return pending
  }
}

/** Reads a run by its id: once for its kept steps, or again and again until it ends. */
function createRunFollower(book: RunBook) {
  const timers = new Map<string, ReturnType<typeof setTimeout>>()

  const read = (id: string): Promise<boolean> => readRunEvents(book, id)

  /**
   * How many views follow each run. A view that replaces another for the same
   * run mounts before the old one unmounts, so the last one out stops the reads.
   */
  const holders = new Map<string, number>()

  function stop(id: string): void {
    const timer = timers.get(id)
    if (timer !== undefined) clearTimeout(timer)
    timers.delete(id)
  }

  /** One view stops following the run; the reads stop once no view follows it. */
  function unfollow(id: string): void {
    const left = (holders.get(id) ?? 0) - 1
    if (left > 0) {
      holders.set(id, left)
      return
    }
    holders.delete(id)
    stop(id)
  }

  /** Keeps a run that has not ended up to date until it ends or every view called {@link unfollow}. */
  function follow(id: string): void {
    holders.set(id, (holders.get(id) ?? 0) + 1)
    start(id)
  }

  /** Reads the run again after a pause, until it ends. */
  function restart(id: string, afterMs: number): void {
    stop(id)
    setTimeout(() => start(id), afterMs)
  }

  function start(id: string): void {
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
      const followed = book.cards.value[id]
      const pace = followed !== undefined && needsPerson(followed) ? WAITING_MS : FOLLOW_MS
      timers.set(id, setTimeout(tick, Math.min(FOLLOW_MAX_MS, pace * (1 + failures))))
    }
    timers.set(id, setTimeout(tick, 0))
  }

  /**
   * A stream that joined a run late shows only what happened since. Reads
   * the run's log once from its start, so the earlier steps are there too.
   */
  async function catchUp(id: string): Promise<void> {
    const card = book.cards.value[id]
    if (card === undefined || card.sawStart || card.cursor > 0 || timers.has(id)) return
    await read(id)
  }

  const loadSteps = createStepLoader(book)

  function unfollowAll(): void {
    holders.clear()
    for (const id of [...timers.keys()]) stop(id)
  }

  /** Nothing reads this run any more, whoever followed it. */
  function forget(id: string): void {
    holders.delete(id)
    stop(id)
  }

  return { follow, unfollow, restart, catchUp, loadSteps, unfollowAll, forget }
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

/** What the person asks of a run: stop it, or let an ended one keep going. */
function createRunActions(book: RunBook) {
  async function stop(id: string): Promise<void> {
    const card = book.cards.value[id]
    // A second click while the first one is on its way asks nothing new.
    if (card === undefined || !isLive(card.status) || card.stopping) return
    card.stopping = true
    try {
      await runSource(book.incognito.ids.has(id)).stop(id)
    } catch (error) {
      card.stopping = false
      throw error
    }
  }

  /**
   * Asks the server how an ended run stands. A run the stream saw end may
   * not be stored as ended yet, so the read is repeated a few times.
   */
  async function settle(id: string): Promise<void> {
    for (let attempt = 0; attempt < SETTLE_TRIES; attempt += 1) {
      const view = await runSource(book.incognito.ids.has(id)).show(id)
      if (!isLive(view.status)) {
        book.mark(book.adopt(view))
        return
      }
      await new Promise((resolve) => setTimeout(resolve, SETTLE_MS))
    }
  }

  /** "Keep going": the run goes on in a new run that writes into the same answer. */
  async function keepGoing(id: string): Promise<void> {
    const card = book.cards.value[id]
    if (card === undefined || isLive(card.status)) return
    try {
      book.mark(book.handOver(id, await runSource(book.incognito.ids.has(id)).keepGoing(id)))
    } catch (error) {
      // 409: this run cannot go on any more, so the button leaves.
      if (error instanceof ApiError && error.status === 409) card.continuable = false
      throw error
    }
  }

  /** Sends the person's answers to a run that asked; it goes on with them. */
  async function answer(id: string, answers: ChatRunAnswer[]): Promise<void> {
    const card = book.cards.value[id]
    if (card === undefined) return
    try {
      book.mark(book.adopt(await runSource(book.incognito.ids.has(id)).answer(id, answers)))
    } catch (error) {
      // 409: the run asks nothing any more, so the questions leave.
      if (error instanceof ApiError && error.status === 409) card.questions = null
      throw error
    }
  }

  return { stop, settle, keepGoing, answer }
}

/** How long after a message went out its chat's waiting run is read again. */
const MESSAGE_ANSWER_MS = 1500

/**
 * A message written while a run of the chat waits with its questions is the
 * answer to them: the server ends that run. The card leaves at once, and the
 * run is read again soon, so its steps say how the questions were answered.
 */
function createMessageAnswer(book: RunBook, follower: ReturnType<typeof createRunFollower>) {
  return function messageSent(chatId: number | null, inIncognito = false): void {
    if (chatId === null && !inIncognito) return
    for (const card of Object.values(book.cards.value)) {
      const ofThisChat = inIncognito ? book.incognito.ids.has(card.id) : card.chatId === chatId
      if (!ofThisChat || card.status !== 'waiting_for_you' || !card.questions) continue
      card.questions = null
      book.mark(card)
      const id = card.id
      follower.restart(id, MESSAGE_ANSWER_MS)
    }
  }
}

/** The newest of these incognito runs the session still has. */
async function newestIncognitoRun(ids: string[]): Promise<ChatRunView | undefined> {
  const views = await Promise.all(
    ids.map((id) =>
      runSource(true)
        .show(id)
        .catch(() => null)
    )
  )
  return views
    .filter((view): view is ChatRunView => view !== null)
    .sort((a, b) => b.startedAt - a.startedAt)[0]
}

/** What the store does for this tab's incognito chat: its runs are read through the session. */
function createIncognitoSteps(book: RunBook, follower: ReturnType<typeof createRunFollower>) {
  /**
   * A stream frame of a run. An incognito run that ends in its stream shows
   * its files here: no stored message brings them to the page.
   */
  function ingestStream(
    localMessageId: string,
    chatId: number | undefined,
    metadata: Record<string, unknown>,
    inIncognito = false
  ): void {
    book.ingestStream(localMessageId, chatId, metadata, inIncognito)
    const id = metadata.run_id
    if (inIncognito && metadata.event === 'run.ended' && typeof id === 'string') {
      void showEndedIncognito(id)
    }
  }

  /**
   * The run reports its end before it has stored its last state: a view
   * read that early still works and lacks the last files. Its files are
   * shown, its state is not: the card already says the run ended. It is
   * read again until it has ended, a few times at most.
   */
  async function showEndedIncognito(id: string, tries = 0): Promise<void> {
    try {
      const view = await runSource(true).show(id)
      const early = isLive(view.status)
      if (!early) book.mark(book.adopt(view))
      await showIncognitoAnswer(book.runOfLocalMessage.value, view)
      if (early && tries < ENDED_READ_TRIES) {
        setTimeout(
          () => void showEndedIncognito(id, tries + 1),
          Math.min(FOLLOW_MAX_MS, FOLLOW_MS * (1 + tries))
        )
      }
    } catch {
      // The session ended meanwhile: there is nothing left to show.
    }
  }

  /**
   * After a reload of an incognito tab: the answers get their runs back, and
   * a run that still works is followed again by the card that shows it.
   */
  async function restoreIncognito(runsOfMessages: Record<string, string>): Promise<void> {
    for (const [local, id] of Object.entries(runsOfMessages)) {
      if (typeof id !== 'string' || id === '') continue
      book.incognito.ids.add(id)
      book.runOfLocalMessage.value[local] = id
      try {
        book.mark(book.adopt(await runSource(true).show(id)))
      } catch {
        // A run the session no longer has shows no card; the answer stays.
      }
    }
  }

  /**
   * The run of an incognito answer whose stream was cut before it named its
   * run (a reload, a dropped connection): the newest run of the session,
   * unless another answer shows it. True when the answer has its run.
   */
  async function findLostIncognitoRun(
    localMessageId: string,
    sessionRuns?: string[]
  ): Promise<boolean> {
    if (book.runOfLocalMessage.value[localMessageId] !== undefined) return true
    try {
      const newest = await newestIncognitoRun(sessionRuns ?? (await incognitoSessionRuns()))
      if (newest === undefined || Object.values(book.runOfLocalMessage.value).includes(newest.id)) {
        return false
      }
      book.incognito.ids.add(newest.id)
      book.runOfLocalMessage.value[localMessageId] = newest.id
      book.mark(book.adopt(newest))
      return true
    } catch {
      // Without its session the answer has no run to find.
      return false
    }
  }

  /** The incognito chat ends: its cards go, and nothing of it is read again. */
  function dropIncognito(): void {
    for (const id of book.incognito.ids) follower.forget(id)
    book.incognito.drop()
  }

  return { ingestStream, restoreIncognito, findLostIncognitoRun, dropIncognito }
}

/**
 * The chat runs the signed-in person can see: each run with its steps, and
 * the chats in which a run works or waits for them.
 *
 * The chat stream follows a run only for a few minutes and never across a
 * reload. After that the run is read by its id until it ends, so a card
 * keeps moving in a tab that was reloaded or opened later.
 */
export const useChatRunsStore = defineStore('chatRuns', () => {
  const book = createRunBook()
  const follower = createRunFollower(book)
  const marks = createMarksWatch(book)
  const actions = createRunActions(book)
  const messageSent = createMessageAnswer(book, follower)
  const incognito = createIncognitoSteps(book, follower)
  const chatLoads = new Map<number, { at: number; pending: Promise<void> }>()

  /** Reads the runs of a chat, so its answers get their cards back after a reload. */
  function openChat(chatId: number): Promise<void> {
    // A guest has one chat, and its runs are read through the guest's session.
    const guest = guestSession()
    if (!useAuthStore().isAuthenticated && guest === null) return Promise.resolve()
    const known = chatLoads.get(chatId)
    if (known !== undefined && Date.now() - known.at < CHAT_FRESH_MS) return known.pending
    const pending = (guest === null ? fetchChatRuns(chatId) : fetchGuestRuns(guest))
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

  /** The stored answers of a chat that one of its runs still writes. A run that waits has ended its stream. */
  async function unfinishedAnswers(chatId: number): Promise<number[]> {
    await openChat(chatId)
    return Object.values(book.cards.value)
      .filter((card) => card.chatId === chatId && card.messageId !== null)
      .filter((card) => isLive(card.status) && card.status !== 'waiting_for_you')
      .map((card) => card.messageId as number)
  }

  /** The run that still works in a chat, or in the open incognito chat, which has no ID. */
  function workingIn(chatId: number | null, inIncognito = false): RunCardState | null {
    if (chatId === null && !inIncognito) return null
    return (
      Object.values(book.cards.value).find(
        (card) =>
          (inIncognito ? book.incognito.ids.has(card.id) : card.chatId === chatId) &&
          (card.status === 'queued' || card.status === 'running' || makesMedia(card))
      ) ?? null
    )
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
    ingestStream: incognito.ingestStream,
    incognitoOfMessages: book.incognito.ofMessages,
    restoreIncognito: incognito.restoreIncognito,
    findLostIncognitoRun: incognito.findLostIncognitoRun,
    dropIncognito: incognito.dropIncognito,
    openChat,
    unfinishedAnswers,
    workingIn,
    follow: follower.follow,
    unfollow: follower.unfollow,
    catchUp: follower.catchUp,
    loadSteps: follower.loadSteps,
    stop: actions.stop,
    settle: actions.settle,
    keepGoing: actions.keepGoing,
    answer: actions.answer,
    messageSent,
    loadMarks: marks.loadMarks,
    watchMarks: marks.watchMarks,
    reset,
  }
})
