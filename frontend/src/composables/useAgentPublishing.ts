import { computed, ref, type ComputedRef, type Ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useDialog } from '@/composables/useDialog'
import { useNotification } from '@/composables/useNotification'
import { agentFieldPath, agentsApi, type AgentTriggers } from '@/services/api/agentsApi'
import { ApiError } from '@/services/api/httpClient'
import { takeAgent, useAgentsStore } from '@/stores/agents'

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

type Question = { title: string; message?: () => string }
export type PublishResult = 'published' | 'unchanged' | 'stopped'
export type PublishOptions = {
  question: Question
  changelog?: string
  /** What the person reads afterwards: the words of the button they pressed. */
  texts: { done: string; failed: string }
}

/** One question at a time: a publish, an update or a restore is looked up, asked or running. */
const publishing = ref(false)
let instructionSaves: Promise<unknown> = Promise.resolve()
let saveInstructions: (() => unknown) | null = null
/** Counts the saves of instructions: they are no part of the draft, so the store does not notice. */
export const instructionsSaved = ref(0)
/** The instructions on the page are not the saved ones. */
export const instructionsUnsaved = ref(false)

/** The instructions are saved apart from the draft. A publish has to wait for them too. */
export function trackInstructionSave(run: Promise<unknown>): void {
  instructionSaves = Promise.allSettled([instructionSaves, run]).then(() => {
    instructionsSaved.value += 1
  })
}

/** Who saves them when a button needs them saved. Null when their field leaves the page. */
export function onSaveInstructions(save: (() => unknown) | null): void {
  saveInstructions = save
}

export function useAgentPublishing(): {
  publishing: Ref<boolean>
  waiting: ComputedRef<Record<string, unknown>>
  flushEdits: () => Promise<void>
  confirmTaskStarts: (agentId: number, names: Names, question: Question) => Promise<boolean>
  publishAgent: (agentId: number, options: PublishOptions) => Promise<PublishResult>
} {
  const { t } = useI18n()
  const { confirm } = useDialog()
  const store = useAgentsStore()
  const { success, error, warning } = useNotification()

  /** For the button that was clicked: a disabled one would lose the focus its question gives back. */
  const waiting = computed(() =>
    publishing.value ? { 'aria-disabled': true, class: 'opacity-50 pointer-events-none' } : {}
  )

  /** Saves what the person typed: the server says what a publish of the saved agent turns on. */
  async function flushEdits(): Promise<void> {
    if (instructionsUnsaved.value) saveInstructions?.()
    await instructionSaves
    // Their field said why. Going on would test or publish the old ones.
    if (instructionsUnsaved.value) throw new Error('instructions_unsaved')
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
    question: Question
  ): Promise<boolean> {
    const starts = await sentence(agentId, names)
    if (store.current?.id !== agentId) return false
    const message = [question.message?.(), starts].filter(Boolean).join('\n\n')
    return message === '' || (await confirm({ title: question.title, message }))
  }

  /** False when the draft could not be saved. The store said so already: no second message. */
  async function saved(save: () => Promise<void>): Promise<boolean> {
    try {
      await save()
      return true
    } catch {
      return false
    }
  }

  /** Makes the saved agent the one that runs, and says how that went. */
  async function publishAgent(agentId: number, options: PublishOptions): Promise<PublishResult> {
    if (publishing.value) return 'stopped'
    publishing.value = true
    try {
      if (!(await saved(flushEdits))) return 'stopped'
      const ok = await confirmTaskStarts(agentId, onPublish, options.question)
      if (!ok || !(await saved(store.saveDraft))) return 'stopped'
      await agentsApi.publish(agentId, options.changelog ?? '')
      takeAgent(store, await agentsApi.get(agentId))
      success(options.texts.done)
      return 'published'
    } catch (err) {
      const message = err instanceof Error ? err.message : ''
      const code = err instanceof ApiError ? (err.code ?? '') : ''
      if (code === 'nothing_changed' || message.includes('nothing_changed')) {
        warning(t('assistants.nothingChanged'))
        // The toast explains already; the fresh status is best-effort.
        await agentsApi
          .get(agentId)
          .then((fresh) => takeAgent(store, fresh))
          .catch(() => undefined)
        return 'unchanged'
      }
      const path = agentFieldPath(err)
      if (path) store.setFieldError(path, message)
      error(options.texts.failed)
      return 'stopped'
    } finally {
      publishing.value = false
    }
  }

  return { publishing, waiting, flushEdits, confirmTaskStarts, publishAgent }
}
