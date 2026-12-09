/**
 * What the run card shows for one chat run, and how the run's events change
 * it. The same events arrive two ways: as `chat_run` frames while the chat
 * stream follows the run, and from the run's event log afterwards. Both go
 * through {@link applyRunEvent}, so the card reads the same either way.
 */
export type RunStatus =
  | 'queued'
  | 'running'
  | 'waiting_for_you'
  | 'completed'
  | 'stopped'
  | 'budget_used'
  | 'interrupted'
  | 'failed'

export type PlanItemState = 'pending' | 'in_progress' | 'done'

export interface RunPlanItem {
  text: string
  state: PlanItemState
}

/** What the run does right now: a tool by name, the model, or the closing answer. */
export type RunActivity =
  { kind: 'tool'; tool: string } | { kind: 'thinking' } | { kind: 'wrapUp' } | null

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
  activity: RunActivity
  /** The run folded its notes: earlier steps were summarized. */
  summarized: boolean
  /** Sequence number of the last event read from the log; 0 before the log was read. */
  cursor: number
  /** Stop was asked for and the run has not ended yet. */
  stopping: boolean
}

export interface RunEvent {
  event: string
  data: Record<string, unknown>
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
    activity: { kind: 'thinking' },
    summarized: false,
    cursor: 0,
    stopping: false,
  }
}

function planFrom(items: unknown): RunPlanItem[] | null {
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

/** Applies one event of the run to its card. Unknown events change nothing. */
export function applyRunEvent(card: RunCardState, { event, data }: RunEvent, now: number): void {
  switch (event) {
    case 'run.started':
      if (typeof data.chat_id === 'number') card.chatId = data.chat_id
      break
    case 'step':
      if (typeof data.step === 'number') card.steps = Math.max(card.steps, data.step)
      card.activity = { kind: 'thinking' }
      break
    case 'tool.call':
      if (typeof data.tool === 'string' && data.tool !== '') {
        card.activity = { kind: 'tool', tool: data.tool }
      }
      break
    case 'tool.result':
      card.activity = { kind: 'thinking' }
      break
    case 'plan.updated': {
      const plan = planFrom(data.items)
      if (plan !== null) card.plan = plan
      break
    }
    case 'notes.compacted':
      card.summarized = true
      break
    case 'run.wrap_up':
      card.activity = { kind: 'wrapUp' }
      break
    case 'run.waiting':
      card.status = 'waiting_for_you'
      break
    case 'run.resumed':
      card.status = 'running'
      break
    case 'run.ended':
      card.status = isRunStatus(data.status) ? data.status : 'completed'
      card.finishedAt ??= now
      card.activity = null
      card.stopping = false
      break
  }
}

/**
 * The tools the card names in words. Any other tool (an app, a connector, a
 * skill) is shown as "Using a tool": its technical name says nothing to the
 * person.
 */
const NAMED_TOOLS: ReadonlySet<string> = new Set([
  'web_search',
  'web_fetch',
  'knowledge_search',
  'read_document',
  'list_files',
  'analyze_image',
  'code_execution',
  'conversation_search',
  'update_plan',
  'ask_user',
])

/** The i18n key under `chat.run.activity` for what the run does right now. */
export function activityKey(activity: RunActivity): string | null {
  if (activity === null) return null
  if (activity.kind === 'thinking') return 'thinking'
  if (activity.kind === 'wrapUp') return 'wrapUp'
  return NAMED_TOOLS.has(activity.tool) ? activity.tool : 'tool'
}

export interface RunDuration {
  unit: 'seconds' | 'minutes'
  value: number
}

/** How long a run took, in the unit a person would say it in. */
export function runDuration(startedAt: number, endedAt: number): RunDuration {
  const seconds = Math.max(0, Math.round((endedAt - startedAt) / 1000))
  if (seconds < 60) return { unit: 'seconds', value: Math.max(1, seconds) }
  return { unit: 'minutes', value: Math.round(seconds / 60) }
}
