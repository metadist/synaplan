/**
 * Composable for persisting user input across reloads/auth
 * Saves chat messages and file selections to localStorage
 */

import { watch, onBeforeUnmount, type Ref } from 'vue'
import {
  DRAFT_MAX_AGE_MS as MAX_AGE_MS,
  draftAccount,
  draftSlot,
  draftsForgotten,
} from '@/services/draftStorage'

interface PersistedInput {
  message?: string
  timestamp: number
}

interface PersistedFiles {
  files: Array<{
    name: string
    size: number
    type: string
    lastModified: number
  }>
  timestamp: number
}

/** A draft's text, attached files and pasted blocks each have a slot. */
const DRAFT_KINDS = ['', 'attach_', 'pasted_']

/** Drops a storage slot; a storage that refuses is treated as already empty. */
function forgetSlot(key: string): void {
  try {
    localStorage.removeItem(key)
  } catch {
    /* ignore */
  }
}

/** Storage key of one chat's slot, or the bare prefix while no chat is open. */
function chatSlotKey(
  prefix: string,
  chatId: Ref<number | null> | undefined,
  idOverride?: number | null
): string {
  const id = idOverride !== undefined ? idOverride : chatId?.value
  return id !== undefined && id !== null ? `${prefix}_${id}` : prefix
}

/**
 * Whether this browser holds a draft for a chat: text, attached files or
 * pasted blocks under `baseKey`, not older than a draft is kept.
 */
export function hasPersistedDraft(baseKey: string, chatId: number): boolean {
  return DRAFT_KINDS.some((kind) => {
    try {
      const stored = localStorage.getItem(
        draftSlot(draftAccount.value, `${kind}${baseKey}_${chatId}`)
      )
      if (!stored) return false
      const { timestamp } = JSON.parse(stored) as { timestamp?: unknown }
      return typeof timestamp === 'number' && Date.now() - timestamp <= MAX_AGE_MS
    } catch {
      return false
    }
  })
}

/** Hands what one chat's draft holds to another chat, unless that one has a draft itself. */
export function movePersistedDraft(baseKey: string, from: number, to: number): void {
  if (from === to || hasPersistedDraft(baseKey, to)) return
  for (const kind of DRAFT_KINDS) {
    const slot = draftSlot(draftAccount.value, `${kind}${baseKey}`)
    try {
      const stored = localStorage.getItem(`${slot}_${from}`)
      if (stored) localStorage.setItem(`${slot}_${to}`, stored)
    } catch {
      continue
    }
    forgetSlot(`${slot}_${from}`)
  }
}

/**
 * The chat the composer's content belongs to. A composer that goes away in the
 * very moment its chat is replaced never learns of the new one: its text must
 * not become that chat's draft. Content of no chat yet goes to the one now on
 * screen, as it does while the composer stays.
 */
function chatOfContent(chatId?: Ref<number | null>): () => number | null | undefined {
  let known = chatId?.value
  if (chatId) watch(chatId, (id) => (known = id))
  return () => known ?? chatId?.value
}

interface DraftHandover {
  filled: () => boolean
  /** Store the composer's content as the draft of the chat on screen. */
  keep: () => void
  /** Take the content off the screen; what is stored stays. */
  empty: () => void
  /** Load the draft of the chat now on screen. */
  restore: () => void
}

/** Whose the composer's content is, and whether it may be stored at all. */
interface DraftContent {
  owner: () => number | null
  mayStore: () => boolean
  /** The person changed the content while drafts are kept: from here on it is a draft. */
  edited: () => void
}

/**
 * When `held` turns true, what the composer holds stays the draft of the chat
 * being left, and the composer empties for the chat being opened. When `held`
 * turns false, what was typed meanwhile becomes the draft of the chat now on
 * screen; an empty composer gets that chat's own draft instead.
 */
function onDraftHandover(
  held: Ref<boolean> | undefined,
  disabled: Ref<boolean> | undefined,
  handover: DraftHandover
): DraftContent {
  const isDisabled = () => disabled?.value === true
  if (held) {
    watch(held, (now, before) => {
      if (now === before || isDisabled()) return
      if (now) {
        handover.keep()
        handover.empty()
      } else if (handover.filled()) handover.keep()
      else handover.restore()
    })
  }

  // Typed in an incognito chat: ending that chat does not make it a draft.
  let secret = false
  if (disabled) watch(disabled, (now) => (secret = !now), { flush: 'sync' })

  const { owner, signedOut } = followAccount({
    swap: (change, fromGuest) => {
      const isHeld = held?.value === true
      if (!fromGuest) {
        if (!isDisabled() && (!isHeld || handover.filled())) handover.keep()
        handover.empty()
      }
      change()
      if (!isDisabled() && !isHeld && !handover.filled()) handover.restore()
    },
    letGo: handover.empty,
  })
  return {
    owner,
    mayStore: () => !secret && !signedOut(),
    edited: () => (secret = false),
  }
}

/**
 * The content stays with the account it was typed in: also when the session
 * has ended, and when another account signs in while the page is on screen.
 * What a guest typed goes with them into their account. Once the person has
 * signed out, nothing is stored until somebody signs in: an upload that
 * finishes late must not leave a draft behind.
 */
function followAccount(content: {
  swap: (change: () => void, fromGuest: boolean) => void
  letGo: () => void
}) {
  let owner = draftAccount.value
  let signedOut = false
  watch(
    draftAccount,
    (now) => {
      if (now === null || now === owner) return
      const fromGuest = owner === null && !signedOut
      content.swap(() => {
        owner = now
        signedOut = false
      }, fromGuest)
    },
    { flush: 'sync' }
  )
  watch(
    draftsForgotten,
    () => {
      content.letGo()
      owner = null
      signedOut = true
    },
    { flush: 'sync' }
  )
  return { owner: () => owner, signedOut: () => signedOut }
}

/**
 * The same chat can be open in two tabs. A tab that goes away, or whose session
 * ends, stores its content once more: content nobody changed here must not
 * replace, or remove, what was typed in the other tab since.
 */
function sinceLastSync() {
  let known = ''
  return {
    /** This is what the slot and the field both hold now. */
    synced: (content: string) => (known = content),
    isOutdated: (mine: string, stored: string) =>
      mine === known && stored !== '' && stored !== mine,
  }
}

/**
 * Persist chat input message
 * Uses chat-specific storage key to prevent drafts appearing in wrong chats
 */
export function useInputPersistence(
  baseKey: string,
  chatId?: Ref<number | null>,
  content: Pick<DraftContent, 'owner' | 'mayStore'> = {
    owner: () => draftAccount.value,
    mayStore: () => true,
  }
) {
  /**
   * Get storage key for a given chat id (falls back to the reactive chatId, then to the
   * bare base key for the no-chat-yet case).
   */
  function getStorageKey(idOverride?: number | null): string {
    return chatSlotKey(draftSlot(content.owner(), baseKey), chatId, idOverride)
  }

  const { synced, isOutdated } = sinceLastSync()

  /**
   * Save input to localStorage.
   * Pass idOverride to target a specific chat's storage slot (e.g. when flushing a
   * draft for the chat we are leaving before the reactive chatId has updated).
   */
  function saveInput(message: string, idOverride?: number | null) {
    if (!content.mayStore() || isOutdated(message, readInput(idOverride) ?? '')) return
    synced(message)
    if (!message.trim()) {
      clearInput(idOverride)
      return
    }

    const data: PersistedInput = {
      message,
      timestamp: Date.now(),
    }

    try {
      localStorage.setItem(getStorageKey(idOverride), JSON.stringify(data))
    } catch (error) {
      console.error('Failed to save input to localStorage:', error)
    }
  }

  /**
   * Load input from localStorage.
   * Pass idOverride to read a specific chat's storage slot.
   */
  function loadInput(idOverride?: number | null): string | null {
    const message = readInput(idOverride)
    synced(message ?? '')
    return message
  }

  function readInput(idOverride?: number | null): string | null {
    try {
      const stored = localStorage.getItem(getStorageKey(idOverride))
      if (!stored) return null

      const data: PersistedInput = JSON.parse(stored)

      if (Date.now() - data.timestamp > MAX_AGE_MS) {
        clearInput(idOverride)
        return null
      }

      return data.message || null
    } catch (error) {
      console.error('Failed to load input from localStorage:', error)
      return null
    }
  }

  /**
   * Clear input from localStorage.
   * Pass idOverride to target a specific chat's storage slot.
   */
  function clearInput(idOverride?: number | null) {
    try {
      localStorage.removeItem(getStorageKey(idOverride))
    } catch (error) {
      console.error('Failed to clear input from localStorage:', error)
    }
  }

  return {
    saveInput,
    loadInput,
    clearInput,
  }
}

/**
 * Persist file selections
 * Note: Can't store File objects directly, only metadata
 * User will need to re-select files after reload
 */
export function useFilePersistence(storageKey: string) {
  // An upload the session runs out under stores the list after the account is gone.
  const { owner, signedOut } = followAccount({ swap: (change) => change(), letGo: () => {} })
  const slot = () => draftSlot(owner(), `files_${storageKey}`)

  /**
   * Save file metadata (not the actual files!)
   */
  function saveFileMetadata(files: File[]) {
    if (signedOut()) return
    if (files.length === 0) {
      clearFiles()
      return
    }

    const data: PersistedFiles = {
      files: files.map((f) => ({
        name: f.name,
        size: f.size,
        type: f.type,
        lastModified: f.lastModified,
      })),
      timestamp: Date.now(),
    }

    try {
      localStorage.setItem(slot(), JSON.stringify(data))
    } catch (error) {
      console.error('Failed to save file metadata to localStorage:', error)
    }
  }

  /**
   * Load file metadata (returns file info for display)
   */
  function loadFileMetadata(): PersistedFiles['files'] | null {
    try {
      const stored = localStorage.getItem(slot())
      if (!stored) return null

      const data: PersistedFiles = JSON.parse(stored)

      // Check age
      if (Date.now() - data.timestamp > MAX_AGE_MS) {
        clearFiles()
        return null
      }

      return data.files
    } catch (error) {
      console.error('Failed to load file metadata from localStorage:', error)
      return null
    }
  }

  /**
   * Clear file metadata from localStorage
   */
  function clearFiles() {
    try {
      localStorage.removeItem(slot())
    } catch (error) {
      console.error('Failed to clear file metadata from localStorage:', error)
    }
  }

  return {
    saveFileMetadata,
    loadFileMetadata,
    clearFiles,
  }
}

/**
 * Auto-persist input as user types
 *
 * @param disabled when true (e.g. during an incognito chat session), nothing
 *                 is written to localStorage — drafts must not survive the
 *                 session. Reads keep working so a pre-existing draft is
 *                 restored once persistence is re-enabled.
 * @param held     when true, the app is replacing the chat on screen with an
 *                 empty one (Start chat, New Chat). Text typed meanwhile is
 *                 meant for the chat being opened: it stays in the composer,
 *                 no chat's draft is written or loaded, and on release it
 *                 becomes the draft of the chat then on screen.
 */
export function useAutoPersist(
  inputRef: Ref<string>,
  baseKey: string,
  chatId?: Ref<number | null>,
  disabled?: Ref<boolean>,
  held?: Ref<boolean>
) {
  const isDisabled = () => disabled?.value === true
  const isHeld = () => held?.value === true
  const contentChat = chatOfContent(chatId)
  const content = onDraftHandover(held, disabled, {
    filled: () => inputRef.value.trim() !== '',
    empty: () => {
      inputRef.value = ''
    },
    keep: () => saveInput(inputRef.value),
    restore: () => {
      inputRef.value = loadInput() || ''
    },
  })
  const { saveInput, loadInput, clearInput } = useInputPersistence(baseKey, chatId, content)

  // Load persisted input on mount
  const persisted = loadInput()
  if (persisted && !inputRef.value && !isDisabled() && !isHeld()) {
    inputRef.value = persisted
  }

  // Watch chatId changes and reload persisted input for new chat
  if (chatId) {
    watch(
      chatId,
      (newId, oldId) => {
        if (newId === oldId) return
        if (isDisabled() || isHeld()) return

        // Flush the current text into the slot we are leaving so it is not lost.
        saveInput(inputRef.value, oldId)

        const incoming = loadInput(newId)

        // Special case: activeChatId transitions from null → realId when a brand-new
        // chat receives its ID from the server. The user (or the test) may have already
        // typed into the field during that window. Carry the text into the new slot
        // instead of wiping it.
        if (!incoming && oldId == null && inputRef.value.trim()) {
          // No copy stays behind: it would come back after the text was sent.
          clearInput(oldId)
          saveInput(inputRef.value, newId)
          return
        }

        inputRef.value = incoming || ''
      },
      { immediate: false }
    )
  }

  // Auto-save as user types (debounced)
  let saveTimeout: ReturnType<typeof setTimeout> | null = null
  watch(
    inputRef,
    (newValue) => {
      if (saveTimeout) clearTimeout(saveTimeout)
      if (isDisabled()) return
      content.edited()
      if (isHeld()) return

      saveTimeout = setTimeout(() => {
        if (isDisabled() || isHeld()) return
        saveInput(newValue)
      }, 500) // Debounce 500ms
    },
    { immediate: false }
  )

  // Flush on leave. The debounced save has not run yet when someone types
  // in a new chat and opens Library immediately; cancelling the timer
  // without writing would drop that draft.
  onBeforeUnmount(() => {
    if (saveTimeout) clearTimeout(saveTimeout)
    if (isDisabled() || isHeld()) return
    saveInput(inputRef.value, contentChat())
  })

  return {
    clearInput,
  }
}

/** Persisted chat-composer attachments (already-uploaded File rows). */
export interface PersistedChatAttachment {
  file_id: number
  filename: string
  file_type: string
  name?: string
  staged?: boolean
}

interface PersistedAttachments {
  files: PersistedChatAttachment[]
  timestamp: number
}

/** A list as one text to compare; an empty one is no draft at all. */
function snapshot(items: object[]): string {
  return items.length === 0 ? '' : JSON.stringify(items)
}

function toPersisted(files: PersistedChatAttachment[]): PersistedChatAttachment[] {
  return files
    .filter((f) => f.file_id > 0)
    .map((f) => ({
      file_id: f.file_id,
      filename: f.filename,
      file_type: f.file_type,
      name: f.name,
      staged: Boolean(f.staged),
    }))
}

function fromPersisted<T extends PersistedChatAttachment>(files: PersistedChatAttachment[]): T[] {
  return files.map((f) => ({ ...f, processing: false }) as unknown as T)
}

/**
 * Persist already-uploaded chat attachments across navigation (#1345).
 * Scoped per chat ID; skipped when `disabled` (incognito). While `held`, the
 * attachments stay in the composer for the chat being opened, as in
 * {@link useAutoPersist}.
 * Accepts richer upload rows (e.g. `processing`); only stable fields are saved.
 */
export function useAttachmentPersist<T extends PersistedChatAttachment>(
  filesRef: Ref<T[]>,
  baseKey: string,
  chatId?: Ref<number | null>,
  disabled?: Ref<boolean>,
  held?: Ref<boolean>
) {
  const storageKey = (id?: number | null) =>
    chatSlotKey(draftSlot(content.owner(), `attach_${baseKey}`), chatId, id)

  const isDisabled = () => disabled?.value === true
  const isHeld = () => held?.value === true
  const contentChat = chatOfContent(chatId)
  const { synced, isOutdated } = sinceLastSync()
  const content = onDraftHandover(held, disabled, {
    filled: () => filesRef.value.length > 0,
    empty: () => {
      filesRef.value = []
    },
    keep: () => save(toPersisted(filesRef.value)),
    restore: () => {
      filesRef.value = fromPersisted<T>(load())
    },
  })

  function save(files: PersistedChatAttachment[], idOverride?: number | null) {
    if (!content.mayStore() || isOutdated(snapshot(files), snapshot(read(idOverride)))) return
    synced(snapshot(files))
    const key = storageKey(idOverride)
    if (files.length === 0) {
      forgetSlot(key)
      return
    }
    const data: PersistedAttachments = { files, timestamp: Date.now() }
    try {
      localStorage.setItem(key, JSON.stringify(data))
    } catch (error) {
      console.error('Failed to save chat attachments:', error)
    }
  }

  function load(idOverride?: number | null): PersistedChatAttachment[] {
    const files = read(idOverride)
    synced(snapshot(files))
    return files
  }

  function read(idOverride?: number | null): PersistedChatAttachment[] {
    try {
      const stored = localStorage.getItem(storageKey(idOverride))
      if (!stored) return []
      const data: PersistedAttachments = JSON.parse(stored)
      if (Date.now() - data.timestamp > MAX_AGE_MS) {
        clear(idOverride)
        return []
      }
      return Array.isArray(data.files) ? data.files : []
    } catch {
      return []
    }
  }

  function clear(idOverride?: number | null) {
    forgetSlot(storageKey(idOverride))
  }

  // Restore on mount for the current chat.
  if (!isDisabled() && !isHeld()) {
    const restored = load()
    if (restored.length > 0 && filesRef.value.length === 0) {
      filesRef.value = fromPersisted<T>(restored)
    }
  }

  if (chatId) {
    watch(
      chatId,
      (newId, oldId) => {
        if (newId === oldId) return
        if (isDisabled()) {
          filesRef.value = []
          return
        }
        if (isHeld()) return
        const incoming = load(newId)
        // null → realId: a new chat got its server id, or the boot opened a
        // chat, while the composer already held attachments (uploads still
        // running included). Carry them over, like the text draft.
        if (oldId == null && incoming.length === 0 && filesRef.value.length > 0) {
          clear(oldId)
          save(toPersisted(filesRef.value), newId)
          return
        }
        save(toPersisted(filesRef.value), oldId)
        filesRef.value = fromPersisted<T>(incoming)
      },
      { immediate: false }
    )
  }

  watch(
    filesRef,
    (files) => {
      if (isDisabled()) return
      content.edited()
      if (isHeld()) return
      save(toPersisted(files))
    },
    { deep: true }
  )

  onBeforeUnmount(() => {
    if (isDisabled() || isHeld()) return
    save(toPersisted(filesRef.value), contentChat())
  })

  return { clearAttachments: clear }
}

export const PASTED_BLOCKS_MAX_BYTES = 100 * 1024

interface PersistedPastedBlocks {
  blocks: Array<{ id: string; content: string }>
  timestamp: number
}

function payloadBytes(blocks: Array<{ id: string; content: string }>): number {
  return new Blob([JSON.stringify(blocks)]).size
}

function isPastedBlock(block: unknown): block is { id: string; content: string } {
  const candidate = block as { id?: unknown; content?: unknown } | null
  return Boolean(
    candidate && typeof candidate.id === 'string' && typeof candidate.content === 'string'
  )
}

/**
 * Persist composer pasted-text blocks per chat. Skipped in incognito. While
 * `held`, the blocks stay in the composer for the chat being opened, as in
 * {@link useAutoPersist}.
 * Caps payload size so a multi-megabyte paste cannot blow localStorage.
 */
export function usePastedBlocksPersist(
  blocksRef: Ref<Array<{ id: string; content: string }>>,
  baseKey: string,
  chatId?: Ref<number | null>,
  disabled?: Ref<boolean>,
  held?: Ref<boolean>
) {
  const storageKey = (id?: number | null) =>
    chatSlotKey(draftSlot(content.owner(), `pasted_${baseKey}`), chatId, id)

  const isDisabled = () => disabled?.value === true
  const isHeld = () => held?.value === true
  const contentChat = chatOfContent(chatId)
  const { synced, isOutdated } = sinceLastSync()
  const content = onDraftHandover(held, disabled, {
    filled: () => blocksRef.value.length > 0,
    empty: () => {
      blocksRef.value = []
    },
    keep: () => save(blocksRef.value),
    restore: () => {
      blocksRef.value = load()
    },
  })

  function save(blocks: Array<{ id: string; content: string }>, idOverride?: number | null) {
    if (!content.mayStore() || isOutdated(snapshot(blocks), snapshot(read(idOverride)))) return
    synced(snapshot(blocks))
    const key = storageKey(idOverride)
    if (blocks.length === 0 || payloadBytes(blocks) > PASTED_BLOCKS_MAX_BYTES) {
      forgetSlot(key)
      return
    }
    const data: PersistedPastedBlocks = { blocks, timestamp: Date.now() }
    try {
      localStorage.setItem(key, JSON.stringify(data))
    } catch (error) {
      if (error instanceof DOMException && error.name === 'QuotaExceededError') {
        forgetSlot(key)
        return
      }
      console.error('Failed to save pasted text blocks:', error)
    }
  }

  function load(idOverride?: number | null): Array<{ id: string; content: string }> {
    const blocks = read(idOverride)
    synced(snapshot(blocks))
    return blocks
  }

  function read(idOverride?: number | null): Array<{ id: string; content: string }> {
    try {
      const stored = localStorage.getItem(storageKey(idOverride))
      if (!stored) return []
      const data: PersistedPastedBlocks = JSON.parse(stored)
      if (Date.now() - data.timestamp > MAX_AGE_MS) {
        clear(idOverride)
        return []
      }
      if (!Array.isArray(data.blocks)) return []
      return data.blocks.filter(isPastedBlock)
    } catch {
      return []
    }
  }

  function clear(idOverride?: number | null) {
    forgetSlot(storageKey(idOverride))
  }

  if (!isDisabled() && !isHeld()) {
    const restored = load()
    if (restored.length > 0 && blocksRef.value.length === 0) {
      blocksRef.value = restored
    }
  }

  if (chatId) {
    watch(
      chatId,
      (newId, oldId) => {
        if (newId === oldId) return
        if (isDisabled()) {
          blocksRef.value = []
          return
        }
        if (isHeld()) return
        const incoming = load(newId)
        if (oldId == null && incoming.length === 0 && blocksRef.value.length > 0) {
          clear(oldId)
          save(blocksRef.value, newId)
          return
        }
        save(blocksRef.value, oldId)
        blocksRef.value = incoming
      },
      { immediate: false }
    )
  }

  watch(
    blocksRef,
    (blocks) => {
      if (isDisabled()) return
      content.edited()
      if (isHeld()) return
      save(blocks)
    },
    { deep: true }
  )

  onBeforeUnmount(() => {
    if (isDisabled() || isHeld()) return
    save(blocksRef.value, contentChat())
  })

  return { clearPastedBlocks: clear }
}
