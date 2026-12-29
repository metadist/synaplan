import { useChatRunsStore } from '@/stores/chatRuns'
import { useChatsStore } from '@/stores/chats'
import { useGuestStore } from '@/stores/guest'
import { useHistoryStore } from '@/stores/history'
import { useIncognitoStore } from '@/stores/incognito'
import type { StreamUpdatePayload } from '@/types/chatStream'
import { IN_PROGRESS_TURN_ID, type ApiActiveRun } from '@/utils/messageMapper'
import { isRecoverableStreamError } from '@/utils/streamError'

/** The run a re-attached stream follows, as the chat history reported it. */
export interface RunAttach {
  runId: string
  partialText: string
  trackId?: number
  /** The cut-off answer the run writes the rest of; its stream belongs into that bubble. */
  continuesMessageId?: number
}

/**
 * A reported run that writes the rest of a cut-off answer names that answer;
 * `partialText` is then only the rest.
 */
export type ReportedRun = ApiActiveRun & { continuesMessageId?: number | null }

export interface ActiveRunAttachmentOptions {
  isGuest: () => boolean
  isStreaming: () => boolean
  /** The chat the running stream belongs to, when the stream session knows it. */
  streamChatId: () => number | null | undefined
  /** The chat whose runs the view shows: the guest's one chat or the active chat. */
  runChatId: () => number | null
  /** Ends the visible stream without telling the backend to stop. */
  finishLocally: () => void
  /** Opens a stream that replays a running turn and follows its live tail. */
  attach: (run: RunAttach) => Promise<void>
}

/**
 * The server-side run the chat view streams: which run this view already
 * follows, which chat the sidebar marks as still answering, and picking a run
 * back up after a reload, a chat switch, or a trip to another view.
 *
 * The run id keeps a later history load (the in-progress poll, a chat switch
 * back and forth) from attaching a second time and rendering the same answer
 * twice. The sidebar mark is what makes leaving mid-answer visible: the turn
 * keeps generating, so the user needs to see which chat is worth returning to.
 */
export function useActiveRunAttachment(options: ActiveRunAttachmentOptions) {
  const chats = useChatsStore()
  const history = useHistoryStore()
  const incognito = useIncognitoStore()

  let attachedRunId: string | null = null
  // The server takes a moment to end a stopped turn and still reports its run.
  const stoppedTracks = new Set<string>()
  const mark = generatingMark()

  /** The server opened a resumable run for the turn this view renders. */
  function noteStarted(runId: unknown): void {
    if (typeof runId !== 'string' || runId === '') return
    attachedRunId = runId
    // Guests have no chat list to mark.
    if (!options.isGuest()) mark.show(options.streamChatId() ?? chats.activeChatId ?? null)
  }

  /**
   * The turn ended on the wire. A recoverable transport drop is not the end of
   * the turn server-side, it keeps generating for whoever comes back, so that
   * case keeps the sidebar mark.
   */
  function noteTerminal(data: StreamUpdatePayload): void {
    attachedRunId = null
    if (isRecoverableStreamError(data)) return
    mark.clear()
  }

  /** An explicit Stop really does end the turn. */
  function noteStopped(trackId?: number): void {
    attachedRunId = null
    if (trackId !== undefined) stoppedTracks.add(String(trackId))
    mark.clear()
  }

  /** A different chat means a different run: the previous attachment no longer applies. */
  function forget(): void {
    attachedRunId = null
  }

  /**
   * Detach (do not cancel) a running turn when the user navigates away or
   * switches chats. The visible stream ends, the turn finishes in the
   * background, and the sidebar follows it quietly so its dot and generated
   * title update when it finishes.
   */
  function detach(): void {
    const runId = attachedRunId
    const chatId = mark.chatId()
    options.finishLocally()
    if (!options.isGuest() && !incognito.active && runId && chatId) {
      chats.watchDetachedRun(chatId, runId)
      // The quiet watch owns that chat's mark from here; a later Stop or turn
      // end in another chat must not clear it under a run that still answers.
      mark.keep(null)
    }
  }

  /**
   * The backend keeps a turn alive across the disconnect and buffers its
   * events; the chat history reports it as `activeRun`. Re-attaching replays
   * what was missed and then follows the live tail, so the answer keeps writing
   * itself instead of leaving the user on a bare prompt.
   */
  async function resumeIfAny(): Promise<void> {
    const stopped = reportedRun(options.isGuest())?.trackId
    if (stopped !== undefined && stoppedTracks.has(stopped)) {
      history.removeMessage(IN_PROGRESS_TURN_ID)
      return
    }
    const reported = await takeReportedRun(options)
    if (!reported) return
    const { run, chatId } = reported

    // Already rendering this turn: the tab that started it never left, or a
    // silent in-progress poll re-reported the same run.
    if (attachedRunId === run.runId || options.isStreaming()) return

    // A multitask turn is reported both as `inProgressTurn` (a provisional card
    // bubble) and as `activeRun`. The live re-attach renders it more
    // completely, so the provisional one leaves.
    history.removeMessage(IN_PROGRESS_TURN_ID)

    attachedRunId = run.runId
    // This view streams the turn again, so its end clears the chat's mark even
    // when the replay does not repeat the run's start.
    if (!options.isGuest()) mark.keep(chatId)
    await options.attach(attachFor(run))
  }

  return { noteStarted, noteTerminal, noteStopped, forget, detach, resumeIfAny }
}

/**
 * The sidebar mark of the chat this view streams. Tracked apart from the stream
 * session's chat even though it starts from it: navigating away clears that one
 * while the turn deliberately keeps running, which is exactly when the mark has
 * to stay.
 */
function generatingMark() {
  const chats = useChatsStore()
  let marked: number | null = null
  return {
    chatId: () => marked,
    /** Whose mark a later end clears; the sidebar itself stays as it is. */
    keep: (chatId: number | null) => {
      marked = chatId
    },
    show: (chatId: number | null) => {
      marked = chatId
      if (chatId !== null) chats.markChatGenerating(chatId, true)
    },
    clear: () => {
      if (marked !== null) chats.markChatGenerating(marked, false)
      marked = null
    },
  }
}

/** What the stream needs to follow a reported run. */
function attachFor(run: ReportedRun): RunAttach {
  // The turn's real track id: an invented one would leave Stop unable to flag
  // the running turn.
  const trackId = Number.parseInt(run.trackId, 10)
  return {
    runId: run.runId,
    partialText: run.partialText,
    trackId: Number.isFinite(trackId) ? trackId : undefined,
    continuesMessageId: run.continuesMessageId ?? undefined,
  }
}

function reportedRun(isGuest: boolean): ApiActiveRun | null {
  return isGuest ? useGuestStore().activeRun : useHistoryStore().activeRun
}

/**
 * The run the history reports for the shown chat, with the stored copies of its
 * answer gone: a loop turn stores its answer when it starts, a spoken reply
 * after its text, and the stream that re-attaches writes that same answer. The
 * sidebar's quiet watch of the chat ends first, so one run is not followed twice.
 */
async function takeReportedRun(
  options: Pick<ActiveRunAttachmentOptions, 'isGuest' | 'runChatId'>
): Promise<{ run: ApiActiveRun; chatId: number | null } | null> {
  const chats = useChatsStore()
  const history = useHistoryStore()
  const chatRuns = useChatRunsStore()
  if (chats.activeChatId) {
    chats.stopDetachedRunWatch(chats.activeChatId)
  }
  const run = reportedRun(options.isGuest())
  if (!run) return null

  const chatId = options.runChatId()
  const stored = new Set(chatId ? await chatRuns.unfinishedAnswers(chatId) : [])
  // That lookup waits on the network. A chat switched meanwhile shows another
  // transcript, and this run's answer must not stream into it.
  if (options.runChatId() !== chatId || reportedRun(options.isGuest())?.runId !== run.runId) {
    return null
  }
  if (run.replyMessageId != null) stored.add(run.replyMessageId)
  for (const message of history.messages.filter(
    (row) => row.backendMessageId != null && stored.has(row.backendMessageId)
  )) {
    history.removeMessage(message.id)
  }
  return { run, chatId }
}
