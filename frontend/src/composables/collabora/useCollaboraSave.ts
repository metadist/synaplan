import { ref, type Ref } from 'vue'
import type { CollaboraState, PostToCollabora } from '@/composables/useCollaboraFrame'

const SAVE_TIMEOUT_MS = 30 * 1000
/** Somebody who goes on typing while the document is saved needs another save, but not for ever. */
const SAVE_ROUNDS = 5

/** Saves the document in the editor, and knows when everything typed so far is in the stored file. */
export function useCollaboraSave(state: Ref<CollaboraState>, post: PostToCollabora) {
  const isModified = ref(false)
  const isSaving = ref(false)

  let running: Promise<boolean> | null = null
  let settle: ((success: boolean) => void) | null = null
  let isWrittenOut = false
  let isChangedMeanwhile = false

  /** Resolves with false when Collabora could not save, or does not answer. */
  function save(): Promise<boolean> {
    if (running) return running
    if (!isModified.value) return Promise.resolve(true)
    if (state.value !== 'ready') return Promise.resolve(false)
    isSaving.value = true
    running = saveAll().finally(() => {
      running = null
      isSaving.value = false
    })
    return running
  }

  async function saveAll(): Promise<boolean> {
    for (let round = 0; round < SAVE_ROUNDS; round++) {
      isChangedMeanwhile = false
      if (!(await saveOnce())) return false
      if (!isChangedMeanwhile) return true
    }
    return false
  }

  function saveOnce(): Promise<boolean> {
    return new Promise((resolve) => {
      const timer = setTimeout(() => settle?.(false), SAVE_TIMEOUT_MS)
      isWrittenOut = false
      settle = (success) => {
        clearTimeout(timer)
        settle = null
        resolve(success)
      }
      post('Action_Save', { DontTerminateEdit: true, DontSaveIfUnmodified: true, Notify: true })
    })
  }

  /** `Doc_ModifiedStatus` */
  function onModified(modified: boolean): void {
    isModified.value = modified
    if (modified) isChangedMeanwhile = true
  }

  /** `Action_Save_Resp` comes when the document is written out. Only after that it goes to the server. */
  function onAnswer(values: Record<string, unknown>): void {
    if (values.success === true) isWrittenOut = true
    else settle?.(values.result === 'unmodified')
  }

  /** `Doc_LastModifiedTime` comes when the server has taken the document. */
  function onStored(): void {
    if (isWrittenOut) settle?.(true)
  }

  /** Nobody answers a save any more. */
  function giveUp(): void {
    settle?.(false)
  }

  return { isModified, isSaving, save, onModified, onAnswer, onStored, giveUp }
}
