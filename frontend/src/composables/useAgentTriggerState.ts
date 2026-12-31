import { onMounted, ref, watch, type Ref } from 'vue'
import { agentsApi, type AgentTriggers } from '@/services/api/agentsApi'
import { useAgentsStore } from '@/stores/agents'
import { instructionsSaved } from './useAgentPublishing'

export const TASK_STATUSES = ['on', 'off', 'paused_auto'] as const

export type TriggerTaskStatus = (typeof TASK_STATUSES)[number]

/** How a saved task is right now, in words: beside its trigger and on the agent's card. */
export const TASK_STATUS_KEYS = {
  on: 'assistants.triggers.taskOn',
  off: 'assistants.triggers.taskOff',
  paused_auto: 'assistants.triggers.taskPausedAuto',
} as const

const ALL_KINDS = ['mail', 'widget', 'whatsapp', 'api', 'mcp', 'desktop']

/** The parts of the builder ask in the same moment. One answer does for all of them. */
const asking = new Map<number, Promise<AgentTriggers>>()

function ask(id: number): Promise<AgentTriggers> {
  const running = asking.get(id)
  if (running) return running
  const request = agentsApi.triggers(id)
  asking.set(id, request)
  queueMicrotask(() => asking.delete(id))
  return request
}

/**
 * What the server answers for the triggers of the open agent: which kinds it
 * offers, and how the saved task behind a schedule or mail rule is right now.
 * The draft says what the person asked for; the task says what will happen.
 */
export function useAgentTriggerState(): {
  savedTasksEnabled: Ref<boolean>
  availableKinds: Ref<string[]>
  changed: Ref<boolean>
  taskStatus: (id: string | undefined) => TriggerTaskStatus | null
  isLive: (id: string | undefined) => boolean
  nextRun: (id: string | undefined) => string | null
  placeName: (id: string | undefined) => string
  reload: () => Promise<void>
} {
  const store = useAgentsStore()
  const savedTasksEnabled = ref(true)
  const availableKinds = ref<string[]>([...ALL_KINDS])
  const rows = ref<AgentTriggers['rows']>([])
  /** The agent that runs is not the saved one any more. */
  const changed = ref(false)
  let request = 0

  async function load(): Promise<void> {
    const id = store.current?.id
    if (id == null) {
      return
    }
    const mine = ++request
    try {
      const resolved = await ask(id)
      if (mine !== request) {
        return
      }
      savedTasksEnabled.value = resolved.savedTasksEnabled
      availableKinds.value = resolved.availableKinds
      rows.value = resolved.rows
      changed.value = resolved.unpublishedChanges === true
    } catch {
      if (mine === request) {
        savedTasksEnabled.value = true
        rows.value = []
      }
    }
  }

  /**
   * Null for a trigger no saved task carries out: there the row only repeats
   * the stored draft, and the checkbox already shows the draft.
   */
  function taskStatus(id: string | undefined): TriggerTaskStatus | null {
    if (!id) {
      return null
    }
    const row = rows.value.find((candidate) => candidate.id === id)
    if (!row || row.savedTaskId == null) {
      return null
    }

    return TASK_STATUSES.find((status) => status === row.status) ?? null
  }

  /** Whether the published version has the trigger on. */
  function isLive(id: string | undefined): boolean {
    return rows.value.some((row) => row.id === id && row.live === true)
  }

  /** When the task of a schedule runs next. Null while it does not run. */
  function nextRun(id: string | undefined): string | null {
    return (id && rows.value.find((row) => row.id === id)?.nextRunAt) || null
  }

  /** What the person calls the mailbox or widget of an event. Empty until the server said it. */
  function placeName(id: string | undefined): string {
    const name = id ? rows.value.find((row) => row.id === id)?.target?.name : undefined
    return typeof name === 'string' ? name : ''
  }

  onMounted(load)
  // Publishing, pausing, archiving and restoring turn the tasks on or off.
  watch(() => [store.current?.id, store.current?.status, store.current?.publishedVersionId], load)

  // Which of the edits count is the server's to say: a new name changes nothing that runs.
  watch([() => store.hasUnsavedWork, instructionsSaved], ([pending]) => {
    if (!pending) void load()
  })

  return {
    savedTasksEnabled,
    availableKinds,
    changed,
    taskStatus,
    isLive,
    nextRun,
    placeName,
    reload: load,
  }
}
