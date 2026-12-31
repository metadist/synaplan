import { z } from 'zod'
import { httpClient } from './httpClient'
import {
  DeleteApiSavedTasksDeleteResponseSchema,
  GetApiSavedTasksListResponseSchema,
  GetApiSavedTasksRunsResponseSchema,
  PatchApiSavedTasksUpdateResponseSchema,
  PostApiSavedTasksCopyResponseSchema,
  PostApiSavedTasksCreateResponseSchema,
  PostApiSavedTasksResumeResponseSchema,
  PostApiSavedTasksRunResponseSchema,
} from '@/generated/api-schemas'

type RawTask = NonNullable<z.infer<typeof GetApiSavedTasksListResponseSchema>['tasks']>[number]
type RawRun = NonNullable<z.infer<typeof GetApiSavedTasksRunsResponseSchema>['runs']>[number]

/**
 * Language-neutral summary contract (see backend SavedTaskSummary): `key`
 * selects the sentence template, `params` holds CODES (when/reads/saves) plus
 * raw interpolation values (at/tz/minutes). The card translates every part —
 * the backend never sends prose, so the sentence is single-language.
 */
export interface SavedTaskSummary {
  key: string
  params: Record<string, string>
}

/** Where a run's result goes, as derived on the server (SavedTaskDelivery). */
export type SavedTaskDelivery = 'email' | 'folder' | 'notion' | 'calendar' | 'reply'

/** The targets a person can pick; the rest only come from authored steps. */
export type SavedTaskDeliveryChoice = 'chat' | 'email'

export interface SavedTask {
  id: number
  promptId: number
  name: string
  enabled: boolean
  triggerType: string
  triggerConfig: Record<string, unknown> | null
  graph: Record<string, unknown> | null
  allowUnattended: boolean
  delivery: SavedTaskDelivery
  chatId: number | null
  nextRunAt: string | null
  lastRunAt: string | null
  consecutiveFailures: number
  autoPaused: boolean
  /** Set while the agent of the task is paused or archived: nothing starts the task. */
  stoppedAgent: 'paused' | 'archived' | null
  /** The agent whose schedule or mail rule the task carries out. */
  agent: NonNullable<RawTask['agent']> | null
  summary: SavedTaskSummary
  /** First ~60 characters of the underlying instruction ("what runs"). */
  instructionPreview: string | null
  waitingApprovalCount: number
  /**
   * Present only on the update response that turned on "Require a signature":
   * the new HMAC secret, shown once. Never returned by list/get.
   */
  webhookSecret?: string
}

type CopyResponse = z.infer<typeof PostApiSavedTasksCopyResponseSchema>
export type SavedTaskCopyChecklistItem = NonNullable<NonNullable<CopyResponse['checklist']>[number]>

export interface SavedTaskCopyResult {
  task: SavedTask
  checklist: SavedTaskCopyChecklistItem[]
}

export interface SavedTaskRun {
  id: number
  status: string
  trigger: string
  messageId: number | null
  planSnapshot: { cards?: unknown[] } | null
  error: string | null
  started: string | null
  finished: string | null
  created: number
  waitingNode: string | null
}

function asRecord(value: unknown): Record<string, unknown> | null {
  return value && typeof value === 'object' && !Array.isArray(value)
    ? (value as Record<string, unknown>)
    : null
}

function asTask(raw: RawTask | undefined): SavedTask {
  if (!raw || raw.id == null || raw.promptId == null || !raw.name) {
    throw new Error('Malformed Saved Task response')
  }
  const params = asRecord(raw.summary?.params) ?? {}
  return {
    id: raw.id,
    promptId: raw.promptId,
    name: raw.name,
    enabled: raw.enabled === true,
    triggerType: raw.triggerType ?? 'manual',
    triggerConfig: asRecord(raw.triggerConfig),
    graph: asRecord(raw.graph),
    allowUnattended: raw.allowUnattended === true,
    delivery: raw.delivery ?? 'reply',
    chatId: raw.chatId ?? null,
    nextRunAt: raw.nextRunAt ?? null,
    lastRunAt: raw.lastRunAt ?? null,
    consecutiveFailures: raw.consecutiveFailures ?? 0,
    autoPaused: raw.autoPaused === true,
    stoppedAgent: raw.stoppedAgent ?? null,
    agent: raw.agent ?? null,
    summary: {
      key: raw.summary?.key ?? 'config.savedTasks.summary.simple',
      params: Object.fromEntries(
        Object.entries(params).map(([key, value]) => [key, String(value ?? '')])
      ),
    },
    instructionPreview: raw.instructionPreview ?? null,
    waitingApprovalCount: raw.waitingApprovalCount ?? 0,
  }
}

function asRun(raw: RawRun | undefined): SavedTaskRun {
  if (!raw || raw.id == null) {
    throw new Error('Malformed Saved Task run response')
  }
  const snapshot = asRecord(raw.planSnapshot)
  return {
    id: raw.id,
    status: raw.status ?? 'failed',
    trigger: raw.trigger ?? 'manual',
    messageId: raw.messageId ?? null,
    planSnapshot: snapshot,
    error: raw.error ?? null,
    started: raw.started ?? null,
    finished: raw.finished ?? null,
    created: raw.created ?? 0,
    waitingNode: raw.waitingNode ?? null,
  }
}

export const savedTasksApi = {
  async list(): Promise<SavedTask[]> {
    const data = await httpClient('/api/v1/saved-tasks', {
      schema: GetApiSavedTasksListResponseSchema,
    })
    return (data.tasks ?? []).map((task) => asTask(task))
  },

  /**
   * `sourceMessageId` is the assistant message whose executed plan the task
   * should replay; without it a rerun asks the planner again.
   */
  async create(promptId: number, name: string, sourceMessageId?: number): Promise<SavedTask> {
    const data = await httpClient('/api/v1/saved-tasks', {
      method: 'POST',
      body: JSON.stringify({
        promptId,
        name,
        ...(sourceMessageId ? { sourceMessageId } : {}),
      }),
      schema: PostApiSavedTasksCreateResponseSchema,
    })
    return asTask(data.task)
  },

  async update(id: number, patch: Record<string, unknown>): Promise<SavedTask> {
    const data = await httpClient(`/api/v1/saved-tasks/${id}`, {
      method: 'PATCH',
      body: JSON.stringify(patch),
      schema: PatchApiSavedTasksUpdateResponseSchema,
    })
    const task = asTask(data.task)
    const secret = data.task?.webhookSecret
    return typeof secret === 'string' && secret ? { ...task, webhookSecret: secret } : task
  },

  /**
   * Runs the task now. `message` is an optional EXTRA instruction — when
   * omitted, the backend runs the task's stored instruction.
   */
  async run(id: number, message = ''): Promise<{ task: SavedTask; run: SavedTaskRun }> {
    const data = await httpClient(`/api/v1/saved-tasks/${id}/run`, {
      method: 'POST',
      body: JSON.stringify(message ? { message } : {}),
      schema: PostApiSavedTasksRunResponseSchema,
    })
    return { task: asTask(data.task), run: asRun(data.run) }
  },

  async runs(id: number): Promise<{ runs: SavedTaskRun[]; retention: string }> {
    const data = await httpClient(`/api/v1/saved-tasks/${id}/runs`, {
      schema: GetApiSavedTasksRunsResponseSchema,
    })
    return {
      runs: (data.runs ?? []).map((run) => asRun(run)),
      retention: data.retention ?? '',
    }
  },

  async copy(id: number): Promise<SavedTaskCopyResult> {
    const data = await httpClient(`/api/v1/saved-tasks/${id}/copy`, {
      method: 'POST',
      schema: PostApiSavedTasksCopyResponseSchema,
    })
    const checklist = (data.checklist ?? []).map((row) => ({
      code: row.code ?? '',
      itemKey: row.itemKey ?? '',
      detail: row.detail ?? null,
    }))
    return { task: asTask(data.task), checklist }
  },

  async remove(id: number): Promise<void> {
    await httpClient(`/api/v1/saved-tasks/${id}`, {
      method: 'DELETE',
      schema: DeleteApiSavedTasksDeleteResponseSchema,
    })
  },

  async resume(id: number): Promise<SavedTask> {
    const data = await httpClient(`/api/v1/saved-tasks/${id}/resume`, {
      method: 'POST',
      schema: PostApiSavedTasksResumeResponseSchema,
    })
    return asTask(data.task)
  },
}
