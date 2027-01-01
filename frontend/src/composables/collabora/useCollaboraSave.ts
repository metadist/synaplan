import { ref, type Ref } from 'vue'
import type { CollaboraState, PostToCollabora } from '@/composables/useCollaboraFrame'

const SAVE_TIMEOUT_MS = 30 * 1000
/** Somebody who goes on typing while the document is saved needs another save, but not for ever. */
const SAVE_ROUNDS = 5

/** Saves the document in the editor, and knows when everything typed so far is in the stored file. */
export function useCollaboraSave(state: Ref<CollaboraState>, post: PostToCollabora) {
  /**
   * Something typed is not in the stored file yet, as far as the page knows.
   * The editor itself calls a document unmodified as soon as it is written
   * out. Whether the server took it is another question, also when the editor
   * saved by itself.
   */
  const isUnstored = ref(false)
  const isSaving = ref(false)

  let isModified = false
  let isWrittenOut = false
  /**
   * Counts how often somebody began to type after the document was written
   * out. The editor uploads one version at a time, and takes the last one it
   * has written when the one before is through. An answer of the server is
   * about the version on its way, not about what was typed or written since.
   */
  let typed = 0
  let written = 0
  let uploading: number | null = null
  let running: Promise<boolean> | null = null
  let settle: ((success: boolean) => void) | null = null

  /** Resolves with false when Collabora could not save, or does not answer. */
  function save(): Promise<boolean> {
    if (running) return running
    if (!isUnstored.value) return Promise.resolve(true)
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
      if (!(await saveOnce())) return false
      if (!isUnstored.value) return true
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
      // Also when the editor has nothing new: only a save tells for sure that the server has it all.
      post('Action_Save', { DontTerminateEdit: true, DontSaveIfUnmodified: false, Notify: true })
    })
  }

  /** `Doc_ModifiedStatus` */
  function onModified(modified: boolean): void {
    if (modified) {
      if (!isModified) typed++
      isUnstored.value = true
    } else {
      written = typed
      uploading ??= written
    }
    isModified = modified
  }

  /** `Action_Save_Resp` comes when the document is written out. Only after that it goes to the server. */
  function onAnswer(values: Record<string, unknown>): void {
    if (values.success === true) isWrittenOut = true
    else settle?.(false)
  }

  /** `Doc_LastModifiedTime` comes when the server has taken the document, whoever asked for that. */
  function onStored(): void {
    const stored = uploading ?? written
    uploading = written > stored ? written : null
    isUnstored.value = isModified || stored < typed
    if (isWrittenOut) settle?.(true)
  }

  /** Nobody answers a save any more. */
  function giveUp(): void {
    settle?.(false)
  }

  /** Another document, or the same one opened again. */
  function reset(): void {
    giveUp()
    isModified = false
    typed = written = 0
    uploading = null
    isUnstored.value = false
  }

  return { isUnstored, isSaving, save, onModified, onAnswer, onStored, giveUp, reset }
}
