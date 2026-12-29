/**
 * Where the run store reads a run and sends what the person asks of it. A
 * run of a stored chat is reached by its id. A run of this tab's incognito
 * chat is reached only through the tab's session: it has no row, no chat
 * and no stored message, so its answer and files come with the run itself.
 * A run of a guest's chat is reached through the guest's session: every
 * guest's run belongs to the one account all guests share.
 */
import {
  answerChatRun,
  continueChatRun,
  fetchChatRun,
  fetchChatRunEvents,
  fetchChatRunSteps,
  stopChatRun,
  type ChatRunAnswer,
  type ChatRunEventsView,
  type ChatRunStepsView,
  type ChatRunView,
} from '@/services/api/chatRunApi'
import {
  answerIncognitoRun,
  continueIncognitoRun,
  fetchIncognitoRun,
  fetchIncognitoRunEvents,
  resumeIncognitoSession,
  stopIncognitoRun,
  type IncognitoRunView,
} from '@/services/api/incognitoApi'
import {
  answerGuestRun,
  continueGuestRun,
  fetchGuestRun,
  fetchGuestRunEvents,
  fetchGuestRunSteps,
  stopGuestRun,
} from '@/services/api/guestRunApi'
import { ApiError } from '@/services/api/httpClient'
import { useAuthStore } from '@/stores/auth'
import { useGuestStore } from '@/stores/guest'
import { useIncognitoStore } from '@/stores/incognito'

export interface RunSource {
  show(id: string): Promise<ChatRunView>
  events(id: string, after: number): Promise<ChatRunEventsView>
  /** The steps of a run that has ended. */
  steps(id: string): Promise<Pick<ChatRunStepsView, 'steps'>>
  stop(id: string): Promise<unknown>
  answer(id: string, answers: ChatRunAnswer[]): Promise<ChatRunView>
  keepGoing(id: string): Promise<ChatRunView>
}

const stored: RunSource = {
  show: (id) => fetchChatRun(id),
  events: (id, after) => fetchChatRunEvents(id, after),
  steps: (id) => fetchChatRunSteps(id),
  stop: (id) => stopChatRun(id),
  answer: (id, answers) => answerChatRun(id, answers),
  keepGoing: (id) => continueChatRun(id),
}

/** The session ended (or this is another tab): to the run store that is a run that is gone. */
function session(): string {
  const secret = useIncognitoStore().secret
  if (secret === null) throw new ApiError(404, 'Incognito session ended')
  return secret
}

const incognito: RunSource = {
  show: (id) => fetchIncognitoRun(session(), id),
  events: (id, after) => fetchIncognitoRunEvents(session(), id, after),
  // An incognito run keeps no steps apart from its log, which lives as long as the session.
  steps: async (id) => {
    const page = await fetchIncognitoRunEvents(session(), id, 0)
    return {
      steps: page.events
        .filter((event) => event.event !== 'text.delta')
        .map((event) => ({ seq: event.seq, event: event.event, data: event.data })),
    } as Pick<ChatRunStepsView, 'steps'>
  },
  stop: (id) => stopIncognitoRun(session(), id),
  answer: (id, answers) => answerIncognitoRun(session(), id, answers),
  keepGoing: (id) => continueIncognitoRun(session(), id),
}

/** The guest's session, while this page is a guest's; a guest without one has no run any more. */
export function guestSession(): string | null {
  if (useAuthStore().isAuthenticated) return null
  return useGuestStore().sessionId
}

function asGuest(): string {
  const id = guestSession()
  if (id === null) throw new ApiError(404, 'Guest session ended')
  return id
}

/**
 * The guest's free messages are used up. The code tells it from a rate
 * limit in front of the app, which answers 429 too and costs no message.
 */
export function isGuestTrialUsedUp(error: unknown): boolean {
  return error instanceof ApiError && error.status === 429 && error.code === 'GUEST_TRIAL_USED_UP'
}

const guest: RunSource = {
  show: (id) => fetchGuestRun(asGuest(), id),
  events: (id, after) => fetchGuestRunEvents(asGuest(), id, after),
  steps: (id) => fetchGuestRunSteps(asGuest(), id),
  stop: (id) => stopGuestRun(asGuest(), id),
  answer: (id, answers) => answerGuestRun(asGuest(), id, answers),
  // "Keep going" costs a free message; the banner counts it at once.
  keepGoing: async (id) => {
    const guestStore = useGuestStore()
    try {
      const view = await continueGuestRun(asGuest(), id)
      const remaining = Math.max(0, guestStore.remainingMessages - 1)
      guestStore.updateCount(remaining, guestStore.maxMessages, remaining === 0)
      return view
    } catch (error) {
      if (isGuestTrialUsedUp(error)) guestStore.updateCount(0, guestStore.maxMessages, true)
      throw error
    }
  },
}

/** The runs this tab's incognito session holds, newest or not; asking also keeps the session alive. */
export function incognitoSessionRuns(): Promise<string[]> {
  return resumeIncognitoSession(session(), useIncognitoStore().ephemeralFileIds)
}

export function runSource(inIncognito: boolean): RunSource {
  if (inIncognito) return incognito
  return guestSession() === null ? stored : guest
}

/**
 * Writes the answer and files of an incognito run into the answer of this
 * page that shows it. A stored chat reloads its messages instead; an
 * incognito chat has only this page. The words of an answer a stream still
 * writes are left to that stream.
 */
export async function showIncognitoAnswer(
  runOfLocalMessage: Record<string, string>,
  view: IncognitoRunView | ChatRunView
): Promise<void> {
  if (!('answer' in view)) return
  const local = Object.entries(runOfLocalMessage).find(([, id]) => id === view.id)?.[0]
  if (local === undefined) return
  const { useHistoryStore } = await import('@/stores/history')
  const message = useHistoryStore().messages.find((candidate) => candidate.id === local)
  if (message === undefined) return

  // The words of an answer a stream still writes are left to that stream; its files are not in it.
  const answer = typeof view.answer === 'string' ? view.answer : ''
  const files = Array.isArray(view.files) ? view.files : []
  // A run that only made a picture ends with no words: null is a run that has not ended.
  const answered = answer.trim() !== '' || (view.answer === '' && files.length > 0)
  if (message.isStreaming !== true && answered) {
    const text = message.parts.find((part) => part.type === 'text')
    if (text !== undefined) text.content = answer
    else if (answer !== '') message.parts.push({ type: 'text', content: answer })
    // The run answered: a failure the page noted when its stream was cut is gone.
    message.errorReason = null
    message.errorMessage = null
    message.errorDebug = null
    message.canRetryModel = false
  }
  if (files.length === 0) return
  message.files ??= []
  const incognitoStore = useIncognitoStore()
  for (const file of files) {
    incognitoStore.registerFile(file.id)
    if (message.files.some((known) => known.id === file.id)) continue
    message.files.push({
      id: file.id,
      filename: file.filename,
      filePath: file.path,
      fileSize: file.size,
      fileType: file.type,
      fileMime: file.mime,
    })
  }
}
