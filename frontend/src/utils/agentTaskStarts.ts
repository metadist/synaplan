import type { AgentDraft, AgentTriggers } from '@/services/api/agentsApi'

/** A saved task of an agent that is off now and will be on. */
export interface StartingTask {
  kind: string
  name: string
}

type Trigger =
  AgentDraft['triggers']['events'][number] | AgentDraft['triggers']['schedules'][number]

/** The schedules and mail rules a publish of this draft turns on. */
export function wantedTasks(draft: AgentDraft | null | undefined): Trigger[] {
  const { events = [], schedules = [] } = draft?.triggers ?? {}
  const rules = events.filter((event) => event.kind === 'mail' && !event.department)
  return [...rules, ...schedules].filter((trigger) => trigger.enabled !== false)
}

/**
 * The tasks a publish of this draft turns on again. A trigger that is off in
 * the draft stays off, and one without a task yet is new, not started again.
 */
export function startsOnPublish(
  draft: AgentDraft | null | undefined,
  state: AgentTriggers
): StartingTask[] {
  if (!state.savedTasksEnabled) return []
  const on = new Set(wantedTasks(draft).map((trigger) => trigger.id))
  return state.rows
    .filter((row) => row.savedTaskId != null && row.status !== 'on' && on.has(row.id))
    .map((row) => ({ kind: row.kind ?? '', name: String(row.target?.name ?? '') }))
}
