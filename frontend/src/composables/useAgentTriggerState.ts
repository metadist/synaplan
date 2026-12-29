import { onMounted, ref, watch, type Ref } from 'vue'
import { agentsApi, type AgentTriggers } from '@/services/api/agentsApi'
import { useAgentsStore } from '@/stores/agents'

export const TASK_STATUSES = ['on', 'off', 'paused_auto'] as const

export type TriggerTaskStatus = (typeof TASK_STATUSES)[number]

/** How a saved task is right now, in words: beside its trigger and on the agent's card. */
export const TASK_STATUS_KEYS = {
  on: 'assistants.triggers.taskOn',
  off: 'assistants.triggers.taskOff',
  paused_auto: 'assistants.triggers.taskPausedAuto',
} as const

const ALL_KINDS = ['mail', 'widget', 'whatsapp', 'api', 'mcp', 'desktop']

/**
 * What the server answers for the triggers of the open agent: which kinds it
 * offers, and how the saved task behind a schedule or mail rule is right now.
 * The draft says what the person asked for; the task says what will happen.
 */
export function useAgentTriggerState(): {
  savedTasksEnabled: Ref<boolean>
  availableKinds: Ref<string[]>
  taskStatus: (id: string | undefined) => TriggerTaskStatus | null
  isLive: (id: string | undefined) => boolean
} {
  const store = useAgentsStore()
  const savedTasksEnabled = ref(true)
  const availableKinds = ref<string[]>([...ALL_KINDS])
  const rows = ref<AgentTriggers['rows']>([])
  let request = 0

  async function load(): Promise<void> {
    const id = store.current?.id
    if (id == null) {
      return
    }
    const mine = ++request
    try {
      const resolved = await agentsApi.triggers(id)
      if (mine !== request) {
        return
      }
      savedTasksEnabled.value = resolved.savedTasksEnabled
      availableKinds.value = resolved.availableKinds
      rows.value = resolved.rows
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

  onMounted(load)
  // Publishing, pausing, archiving and restoring turn the tasks on or off.
  watch(() => [store.current?.id, store.current?.status, store.current?.publishedVersionId], load)

  return { savedTasksEnabled, availableKinds, taskStatus, isLive }
}
