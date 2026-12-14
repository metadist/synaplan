import { nextTick, onUnmounted, watch } from 'vue'
import { i18n } from '@/i18n/instance'
import { useChatRunsStore } from '@/stores/chatRuns'
import { useHistoryStore, type Message } from '@/stores/history'
import { useIncognitoStore } from '@/stores/incognito'

/** How long the transcript waits after a change before this tab keeps it. */
const KEEP_DELAY_MS = 400

/** A message as the tab keeps it: plain data, with its time as a number. */
type KeptMessage = Omit<Message, 'timestamp'> & { timestamp: number }

function keepable(messages: Message[]): KeptMessage[] {
  return messages.map((message) => {
    const kept: Partial<Message> = { ...message }
    // What the model was sent repeats the whole chat on every answer: kept, it would fill the tab's storage.
    delete kept.providerMessages
    delete kept.providerMessagesTruncated
    return {
      ...(kept as Message),
      timestamp: message.timestamp.getTime(),
      // A reload ends the stream: the run card reads the rest of the answer.
      isStreaming: false,
    }
  })
}

function restored(kept: unknown): Message[] {
  if (!Array.isArray(kept)) return []
  return kept
    .filter(
      (entry): entry is KeptMessage =>
        typeof entry === 'object' &&
        entry !== null &&
        typeof (entry as KeptMessage).id === 'string' &&
        Array.isArray((entry as KeptMessage).parts)
    )
    .map((entry) => ({ ...entry, timestamp: new Date(entry.timestamp), isStreaming: false }))
}

/** How often, and how long, an answer the reload cut looks for its run. */
const FIND_RUN_MS = 1500
const FIND_RUN_FOR_MS = 60_000

const pause = (ms: number): Promise<void> => new Promise((resolve) => setTimeout(resolve, ms))

/**
 * The last answer was cut by the reload before its run was named. The
 * server goes on with the turn and starts its run a moment later: the
 * answer works until the session's newest run shows up, and fails when
 * none does. A Stop pressed meanwhile stops the run once it is there.
 */
async function awaitOpenAnswerRun(
  known: Record<string, string>,
  sessionRuns: string[]
): Promise<void> {
  const history = useHistoryStore()
  const runs = useChatRunsStore()
  const incognito = useIncognitoStore()
  const open = history.messages.at(-1)
  if (open?.role !== 'assistant' || known[open.id] !== undefined || open.errorReason) return
  const id = open.id
  open.isStreaming = true
  const until = Date.now() + FIND_RUN_FOR_MS
  let ids: string[] | undefined = sessionRuns
  while (!(await runs.findLostIncognitoRun(id, ids))) {
    ids = undefined
    if (!incognito.active) return
    if (Date.now() >= until) return failOpenAnswer(id)
    await pause(FIND_RUN_MS)
  }
  const message = history.messages.find((candidate) => candidate.id === id)
  if (message?.isStreaming) {
    message.isStreaming = false
    return
  }
  const runId = runs.incognitoOfMessages()[id]
  if (runId !== undefined) void runs.stop(runId)
}

/** No run started for the answer: it says so, unless Stop took it away meanwhile. */
function failOpenAnswer(id: string): void {
  const message = useHistoryStore().messages.find((candidate) => candidate.id === id)
  if (message?.isStreaming !== true) return
  message.isStreaming = false
  message.errorReason = 'unknown'
  message.canRetryModel = true
  if (!message.parts.some((part) => part.content?.trim())) {
    message.parts = [{ type: 'text', content: i18n.global.t('chatError.reason.unknown') }]
  }
}

/**
 * Keeps this tab's incognito chat across a reload: the transcript and the
 * run each answer shows go into the tab's own storage, and come back while
 * the server still keeps the session. Closing the tab, leaving the chat or
 * turning incognito off ends it (see the incognito store).
 */
export function useIncognitoTab(): { restore: () => Promise<boolean> } {
  const incognito = useIncognitoStore()
  const history = useHistoryStore()
  const runs = useChatRunsStore()
  let timer: ReturnType<typeof setTimeout> | null = null

  function keepNow(): void {
    timer = null
    if (!incognito.active) return
    incognito.keep(keepable(history.messages), runs.incognitoOfMessages())
  }

  const stopKeeping = watch(
    () => (incognito.active ? [history.messages, runs.cards] : null),
    (watched) => {
      if (watched === null) return
      if (timer !== null) clearTimeout(timer)
      timer = setTimeout(keepNow, KEEP_DELAY_MS)
    },
    { deep: true }
  )

  // A page that unloads keeps the latest state at once.
  const onPageHide = (): void => {
    if (timer !== null) clearTimeout(timer)
    keepNow()
  }
  window.addEventListener('pagehide', onPageHide)

  const stopDropping = watch(
    () => incognito.active,
    (active) => {
      if (!active) runs.dropIncognito()
    }
  )

  /** Takes back the chat this tab had before the reload. True when there was one. */
  async function restore(): Promise<boolean> {
    if (incognito.active) return false
    const saved = await incognito.resume()
    if (saved === null) return false
    // The chat view clears the transcript when incognito turns on: the restored one comes after that.
    await nextTick()
    history.messages = restored(saved.transcript)
    await runs.restoreIncognito(saved.runs)
    void awaitOpenAnswerRun(saved.runs, saved.sessionRuns)
    return true
  }

  onUnmounted(() => {
    stopKeeping()
    stopDropping()
    window.removeEventListener('pagehide', onPageHide)
    if (timer !== null) clearTimeout(timer)
  })

  return { restore }
}
