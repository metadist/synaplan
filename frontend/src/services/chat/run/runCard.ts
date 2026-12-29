/**
 * What the chat knows about one chat run, and how the run's events change
 * it. The same events arrive two ways: as `chat_run` frames while the chat
 * stream follows the run, and from the run's event log afterwards. Both go
 * through {@link applyRunEvent}, so the run reads the same either way.
 */
import type { RunStep } from './runSteps'

export type RunStatus =
  | 'queued'
  | 'running'
  | 'waiting_for_you'
  | 'completed'
  | 'stopped'
  | 'budget_used'
  | 'interrupted'
  | 'failed'

/** A run waits for an approval or answers of its person, or for pictures, films or speech it started. */
export type RunWaitReason = 'approval' | 'question' | 'media'

export type PlanItemState = 'pending' | 'in_progress' | 'done'

export interface RunPlanItem {
  text: string
  state: PlanItemState
}

/** One question a run asks its person, as the card shows it. */
export interface RunQuestion {
  id: string
  text: string
  options: string[]
  /** Index of the option the run would pick. */
  recommended: number | null
  allowText: boolean
  /** Several options may be ticked. */
  multiple?: boolean
}

export interface RunCardState {
  id: string
  chatId: number | null
  /** The stored answer the run writes into; unknown while its stream is still open. */
  messageId: number | null
  status: RunStatus
  steps: number
  /** Unix milliseconds. */
  startedAt: number
  finishedAt: number | null
  plan: RunPlanItem[]
  /** What the run thought, said and called, in the order it happened. */
  trail: RunStep[]
  /** The trail holds every step of the run; nothing is left to read. */
  trailComplete: boolean
  /** This page saw the run start, so it missed none of its events. */
  sawStart: boolean
  /** Sequence number of the last event read from the log; 0 before the log was read. */
  cursor: number
  /** Stop was asked for and the run has not ended yet. */
  stopping: boolean
  /** What a waiting run waits for; null while it does not wait. */
  waitReason: RunWaitReason | null
  /** What the run asks its person while it waits for answers. */
  questions: RunQuestion[] | null
  /** "Keep going" can be asked of this run; null until the server said so. */
  continuable: boolean | null
  /** The run goes on for one that ended, whose steps left the page with it. */
  tookOver?: boolean
  /** Tools the run called whose result has not come yet, in the order they run. */
  calling?: string[]
  /** Sequence number of the last call or result counted in `calling`: the same event read twice counts once. */
  callingSeq?: number
}

export interface RunEvent {
  event: string
  data: Record<string, unknown>
  /** The event's place in the run's log; null or absent when the sender did not number it. */
  seq?: number | null
}

const LIVE: ReadonlySet<RunStatus> = new Set(['queued', 'running', 'waiting_for_you'])
const STATUSES: ReadonlySet<string> = new Set([
  'queued',
  'running',
  'waiting_for_you',
  'completed',
  'stopped',
  'budget_used',
  'interrupted',
  'failed',
])
const PLAN_STATES: ReadonlySet<string> = new Set(['pending', 'in_progress', 'done'])

export function isRunStatus(value: unknown): value is RunStatus {
  return typeof value === 'string' && STATUSES.has(value)
}

export function isLive(status: RunStatus): boolean {
  return LIVE.has(status)
}

export function emptyRunCard(id: string, startedAt: number): RunCardState {
  return {
    id,
    chatId: null,
    messageId: null,
    status: 'running',
    steps: 0,
    startedAt,
    finishedAt: null,
    plan: [],
    trail: [],
    trailComplete: false,
    sawStart: false,
    cursor: 0,
    stopping: false,
    waitReason: null,
    questions: null,
    continuable: null,
  }
}

export function planFrom(items: unknown): RunPlanItem[] | null {
  if (!Array.isArray(items)) return null
  const plan: RunPlanItem[] = []
  for (const item of items) {
    if (typeof item !== 'object' || item === null) continue
    const { text, state } = item as { text?: unknown; state?: unknown }
    if (typeof text !== 'string' || text.trim() === '') continue
    plan.push({
      text,
      state:
        typeof state === 'string' && PLAN_STATES.has(state) ? (state as PlanItemState) : 'pending',
    })
  }
  return plan
}

export function questionsFrom(items: unknown): RunQuestion[] | null {
  if (!Array.isArray(items)) return null
  const questions: RunQuestion[] = []
  for (const item of items) {
    if (typeof item !== 'object' || item === null) continue
    const { id, text, options, recommended, allowText, multiple } = item as Record<string, unknown>
    if (typeof id !== 'string' || typeof text !== 'string') continue
    const choices = Array.isArray(options)
      ? options.filter((option): option is string => typeof option === 'string')
      : []
    questions.push({
      id,
      text,
      options: choices,
      recommended:
        typeof recommended === 'number' && choices[recommended] !== undefined ? recommended : null,
      allowText: allowText !== false || choices.length === 0,
      multiple: multiple === true && choices.length > 1,
    })
  }
  return questions.length > 0 ? questions : null
}

/**
 * An event `calling` already took in. The stream and the log bring the same
 * events: a log read from its start after the stream would name a running
 * tool twice, and its one result would leave it "running" for good; an old
 * wait read again would forget the tool that runs now.
 */
function alreadyCounted(card: RunCardState, seq: number | null | undefined): boolean {
  if (typeof seq !== 'number') return false
  if (seq <= (card.callingSeq ?? 0)) return true
  card.callingSeq = seq
  return false
}

/** Applies one event of the run to its card. Unknown events change nothing. */
export function applyRunEvent(
  card: RunCardState,
  { event, data, seq }: RunEvent,
  now: number
): void {
  switch (event) {
    case 'run.started':
      card.sawStart = true
      if (typeof data.chat_id === 'number') card.chatId = data.chat_id
      break
    case 'step':
      if (typeof data.step === 'number') card.steps = Math.max(card.steps, data.step)
      break
    case 'tool.call':
      if (alreadyCounted(card, seq)) break
      if (typeof data.tool === 'string' && data.tool !== '') {
        card.calling = [...(card.calling ?? []), data.tool]
      }
      break
    case 'tool.result': {
      if (alreadyCounted(card, seq)) break
      const calling = card.calling ?? []
      const at = calling.indexOf(typeof data.tool === 'string' ? data.tool : '')
      card.calling = at < 0 ? calling : calling.filter((_, index) => index !== at)
      break
    }
    case 'plan.updated': {
      const plan = planFrom(data.items)
      if (plan !== null) card.plan = plan
      break
    }
    case 'run.waiting':
      // A call that waits for its person runs anew once approved; the server names it again then.
      if (!alreadyCounted(card, seq)) card.calling = []
      card.status = 'waiting_for_you'
      card.waitReason = waitReasonFrom(data.reason)
      card.questions = data.reason === 'question' ? questionsFrom(data.questions) : null
      break
    case 'run.resumed':
      card.status = 'running'
      card.waitReason = null
      card.questions = null
      break
    case 'run.ended':
      if (!alreadyCounted(card, seq)) card.calling = []
      // What a working run said of "Keep going" does not hold for the ended one: ask again.
      if (isLive(card.status)) card.continuable = null
      card.status = isRunStatus(data.status) ? data.status : 'completed'
      card.finishedAt ??= now
      card.stopping = false
      card.waitReason = null
      card.questions = null
      break
  }
}

export function waitReasonFrom(value: unknown): RunWaitReason | null {
  return value === 'approval' || value === 'question' || value === 'media' ? value : null
}

/** The run waits for its person: an approval or answers. A run that waits for its media still works. */
export function needsPerson(card: RunCardState): boolean {
  return card.status === 'waiting_for_you' && card.waitReason !== 'media'
}

/** The run waits for pictures, films or speech it started. */
export function makesMedia(card: RunCardState): boolean {
  return card.status === 'waiting_for_you' && card.waitReason === 'media'
}
