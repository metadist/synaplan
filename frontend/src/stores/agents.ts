import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { i18n } from '@/i18n/instance'
import { useNotification } from '@/composables/useNotification'
import {
  agentFieldPath,
  agentsApi,
  type Agent,
  type AgentWritePayload,
  type GalleryCard,
} from '@/services/api/agentsApi'

const SAVE_DEBOUNCE_MS = 600
const NAME_MAX_LENGTH = 128

const t = (key: string) => i18n.global.t(key)

function notifyError(message: string): void {
  try {
    useNotification().error(message)
  } catch {
    // Pinia can construct the store outside of a Vue setup context in tests.
  }
}

function nameValidationError(value: string): string | null {
  const trimmed = value.trim()
  if (trimmed === '') {
    return String(t('assistants.nameRequired'))
  }
  if ([...trimmed].length > NAME_MAX_LENGTH) {
    return String(t('assistants.nameTooLong'))
  }
  return null
}

function messageForPath(path: string, fallback: string): string {
  if (path === 'name') {
    if (/empty|required/i.test(fallback)) {
      return String(t('assistants.nameRequired'))
    }
    if (/128|at most|too long/i.test(fallback)) {
      return String(t('assistants.nameTooLong'))
    }
  }
  return fallback
}

function createSaveTimer(save: () => void) {
  let timer: ReturnType<typeof setTimeout> | undefined
  const stop = () => clearTimeout(timer)
  const restart = () => {
    stop()
    timer = setTimeout(save, SAVE_DEBOUNCE_MS)
  }
  return { stop, restart }
}

/**
 * What a save sends. A name that is not valid stays out, so the other fields
 * still save. So does a draft nobody changed here: the tasks page writes into
 * it too, and what it wrote since must not be undone by a new name.
 */
function writePayload(agent: Agent, nameIsValid: boolean, savedDraft: string): AgentWritePayload {
  const payload: AgentWritePayload = {
    description: agent.description ?? null,
    icon: agent.icon,
    routable: agent.routable,
  }
  if (JSON.stringify(agent.draft) !== savedDraft) {
    payload.draft = agent.draft
  }
  if (nameIsValid) {
    payload.name = (agent.name ?? '').trim()
  }
  return payload
}

/** What the server answered, with the fields the person is still editing. A draft that is still `known` is none of them. */
function withEdits(saved: Agent, local: Agent, known: string): Agent {
  return {
    ...saved,
    name: local.name,
    description: local.description,
    icon: local.icon,
    draft: JSON.stringify(local.draft) === known ? saved.draft : local.draft,
  }
}

export const useAgentsStore = defineStore('agents', () => {
  const gallery = ref<GalleryCard[]>([])
  const current = ref<Agent | null>(null)
  const ownFileCount = ref(0)
  const dirty = ref(false)
  const saving = ref(false)
  const loading = ref(false)
  const fieldErrors = ref<Record<string, string>>({})
  // A failed background save leaves `dirty` set and fieldErrors filled;
  // nameless failures also toast so the builder is never silent.
  const saveTimer = createSaveTimer(() => void saveDraft().catch(() => undefined))
  let inFlightSave: Promise<void> | null = null
  /** The draft of the open agent as the server has it. */
  const savedDraft = ref('')

  const currentId = computed(() => current.value?.id ?? null)
  const hasUnsavedWork = computed(() => dirty.value || saving.value)

  function resetCurrent(agent: Agent | null): void {
    current.value = agent
    savedDraft.value = JSON.stringify(agent?.draft) ?? ''
    ownFileCount.value = 0
    dirty.value = false
    fieldErrors.value = {}
  }

  function setFieldError(path: string, message: string | null): void {
    if (message) {
      fieldErrors.value = { ...fieldErrors.value, [path]: message }
      return
    }
    if (!(path in fieldErrors.value)) {
      return
    }
    const next = { ...fieldErrors.value }
    delete next[path]
    fieldErrors.value = next
  }

  async function loadGallery(): Promise<void> {
    loading.value = true
    try {
      gallery.value = await agentsApi.gallery()
    } finally {
      loading.value = false
    }
  }

  async function load(id: number): Promise<Agent> {
    loading.value = true
    try {
      const loaded = await agentsApi.get(id)
      resetCurrent(loaded)
      return loaded
    } finally {
      loading.value = false
    }
  }

  async function clone(id: number): Promise<Agent> {
    const agent = await agentsApi.clone(id)
    await loadGallery()
    return agent
  }

  /** Answers whether the deleted agent was still the open one. */
  async function remove(id: number): Promise<boolean> {
    // A save that is pending or running must not reach the server after the delete.
    if (current.value?.id === id) await settleSave()
    try {
      await agentsApi.remove(id)
    } catch (error) {
      if (current.value?.id === id && dirty.value) saveTimer.restart()
      throw error
    }
    const wasOpen = current.value?.id === id
    if (wasOpen) clear()
    gallery.value = gallery.value.filter((card) => card.id !== id)
    return wasOpen
  }

  function markDirty(): void {
    dirty.value = true
    saveTimer.restart()
  }

  async function saveDraft(): Promise<void> {
    const agent = current.value
    if (!agent || agent.id == null || !dirty.value || saving.value) {
      return
    }
    // This save takes the pending edits along. Were it to fail, the one still
    // waiting would fail right after it and say so a second time.
    saveTimer.stop()
    const nameError = nameValidationError(agent.name ?? '')
    saving.value = true
    dirty.value = false
    fieldErrors.value = nameError ? { name: nameError } : {}
    const payload = writePayload(agent, !nameError, savedDraft.value)
    const sent = JSON.stringify(agent.draft)
    const run = (async () => {
      try {
        const saved = await agentsApi.update(agent.id!, payload)
        const local = current.value
        if (!local || local.id !== saved.id) {
          if (local?.id != null && dirty.value) saveTimer.restart()
          return
        }
        savedDraft.value = JSON.stringify(saved.draft)
        if (dirty.value) {
          current.value = withEdits(saved, local, sent)
          saveTimer.restart()
          return
        }
        if (nameError) {
          current.value = { ...saved, name: local.name }
          dirty.value = true
          fieldErrors.value = { name: nameError }
          return
        }
        current.value = saved
      } catch (error) {
        dirty.value = true
        const path = agentFieldPath(error)
        const fallback = error instanceof Error ? error.message : String(error)
        if (path) {
          setFieldError(path, messageForPath(path, fallback))
        } else {
          notifyError(String(t('assistants.saveFailed')))
        }
        throw error
      } finally {
        saving.value = false
        inFlightSave = null
      }
    })()
    inFlightSave = run
    await run
  }

  /** Stops the pending save and waits for the one that is running. */
  async function settleSave(): Promise<void> {
    saveTimer.stop()
    await inFlightSave?.catch(() => undefined)
    saveTimer.stop()
  }

  async function flushSave(): Promise<void> {
    await settleSave()
    if (dirty.value) {
      await saveDraft()
    }
  }

  function clear(): void {
    saveTimer.stop()
    resetCurrent(null)
  }

  return {
    gallery,
    current,
    currentId,
    ownFileCount,
    dirty,
    saving,
    loading,
    fieldErrors,
    savedDraft,
    hasUnsavedWork,
    NAME_MAX_LENGTH,
    nameValidationError,
    setFieldError,
    loadGallery,
    load,
    clone,
    remove,
    markDirty,
    saveDraft,
    flushSave,
    clear,
  }
})

/** The open agent as the server has it now. What is typed and not saved yet stays, and is saved in its turn. */
export function takeAgent(store: ReturnType<typeof useAgentsStore>, saved: Agent): void {
  const local = store.current
  if (!local || local.id !== saved.id) return
  store.current = store.hasUnsavedWork ? withEdits(saved, local, store.savedDraft) : saved
  store.savedDraft = JSON.stringify(saved.draft)
  if (!store.hasUnsavedWork) store.fieldErrors = {}
}
