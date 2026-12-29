import { computed, ref, type ComputedRef, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useDialog } from '@/composables/useDialog'
import { agentsApi, type AgentTriggers } from '@/services/api/agentsApi'
import { useAgentsStore } from '@/stores/agents'

type Names = (state: AgentTriggers) => string[] | undefined

/**
 * Publishing, restoring and updating an agent from its template turn on every
 * task it has on, also one the owner turned off on the tasks page. The person
 * reads which before they confirm.
 */
export const onPublish: Names = (state) =>
  // The server refuses a publish without a change, and no task starts.
  state.unpublishedChanges === false ? [] : state.startsOnPublish
export const onTemplateUpdate: Names = (state) => state.startsOnPublish
export const onRestore: Names = (state) => state.startsOnRestore

/** One question at a time: a publish, an update or a restore is looked up, asked or running. */
const publishing = ref(false)
let instructionSaves: Promise<unknown> = Promise.resolve()

/** The instructions are saved apart from the draft. A publish has to wait for them too. */
export function trackInstructionSave(run: Promise<unknown>): void {
  instructionSaves = Promise.allSettled([instructionSaves, run])
}

export function useAgentPublishing(): {
  publishing: Ref<boolean>
  waiting: ComputedRef<Record<string, unknown>>
  flushEdits: () => Promise<void>
  confirmTaskStarts: (
    agentId: number,
    names: Names,
    question: { title: string; message?: () => string }
  ) => Promise<boolean>
} {
  const { t } = useI18n()
  const { confirm } = useDialog()
  const store = useAgentsStore()

  /** For the button that was clicked: a disabled one would lose the focus its question gives back. */
  const waiting = computed(() =>
    publishing.value ? { 'aria-disabled': true, class: 'opacity-50 pointer-events-none' } : {}
  )

  /** Saves what the person typed: the server says what a publish of the saved agent turns on. */
  async function flushEdits(): Promise<void> {
    await instructionSaves
    await store.flushSave()
  }

  async function sentence(agentId: number, names: Names): Promise<string> {
    let starting: string[] | undefined
    try {
      starting = names(await agentsApi.triggers(agentId))
    } catch {
      starting = undefined
    }
    if (!starting) return t('assistants.tasksMayStart')
    return starting.length > 0 ? t('assistants.tasksStart', { names: starting.join('\n · ') }) : ''
  }

  /**
   * Asks when tasks are turned on again, and always when the question has a
   * message of its own. False for a no, and when another agent is open by now.
   */
  async function confirmTaskStarts(
    agentId: number,
    names: Names,
    question: { title: string; message?: () => string }
  ): Promise<boolean> {
    const starts = await sentence(agentId, names)
    if (store.current?.id !== agentId) return false
    const message = [question.message?.(), starts].filter(Boolean).join('\n\n')
    return message === '' || (await confirm({ title: question.title, message }))
  }

  return { publishing, waiting, flushEdits, confirmTaskStarts }
}
