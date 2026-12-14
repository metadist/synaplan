import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import { ApiError, httpClient } from '@/services/api/httpClient'
import {
  leaveIncognitoSession,
  leaveIncognitoSessionLater,
  resumeIncognitoSession,
  touchIncognitoSession,
} from '@/services/api/incognitoApi'

/** How often an open incognito tab gives a sign of life; the server keeps a session 30 minutes after the last one. */
const HEARTBEAT_MS = 5 * 60 * 1000
/** This tab's own storage: it survives a reload and goes when the tab closes. */
const STORAGE_KEY = 'synaplan.incognito'

/** What a reload brings back: the session, its settings, files and transcript. */
export interface IncognitoSaved {
  secret: string
  useSavedContext: boolean
  files: number[]
  /** The transcript as the chat view wrote it, opaque to this store. */
  transcript: unknown
  /** The run each answer of the transcript shows, by the answer's local id. */
  runs: Record<string, string>
}

/** What a tab that came back gets: what it kept, and the runs its session holds. */
export interface IncognitoResumed extends IncognitoSaved {
  sessionRuns: string[]
}

/** 32 random bytes as base64url without padding: the 43 characters the server expects. */
function newSecret(): string {
  const bytes = new Uint8Array(32)
  crypto.getRandomValues(bytes)
  let binary = ''
  for (const byte of bytes) binary += String.fromCharCode(byte)
  return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')
}

function storage(): Storage | null {
  try {
    return window.sessionStorage
  } catch {
    return null
  }
}

function readSaved(): IncognitoSaved | null {
  try {
    const raw = storage()?.getItem(STORAGE_KEY)
    if (!raw) return null
    const saved = JSON.parse(raw) as Partial<IncognitoSaved>
    if (typeof saved.secret !== 'string' || !/^[A-Za-z0-9_-]{43}$/.test(saved.secret)) return null
    return {
      secret: saved.secret,
      useSavedContext: saved.useSavedContext !== false,
      files: Array.isArray(saved.files) ? saved.files.filter((id) => Number.isInteger(id)) : [],
      transcript: saved.transcript ?? null,
      runs: saved.runs && typeof saved.runs === 'object' ? saved.runs : {},
    }
  } catch {
    return null
  }
}

function writeSaved(saved: IncognitoSaved): void {
  try {
    storage()?.setItem(STORAGE_KEY, JSON.stringify(saved))
  } catch {
    // A full or blocked storage only costs the reload: the session goes on.
  }
}

function forgetSaved(): void {
  try {
    storage()?.removeItem(STORAGE_KEY)
  } catch {
    // Nothing was stored.
  }
}

const isGone = (error: unknown): boolean => error instanceof ApiError && error.status === 404

/** A sign of life of a session. A failed one is tried again by the next. */
function touchSession(secret: string, files: number[]): void {
  void touchIncognitoSession(secret, files).catch(() => {
    // The session ends on its own 30 minutes after the last sign of life that arrived.
  })
}

/**
 * After a reload: the chat this tab kept, while the server still keeps its
 * session, with the runs the session holds. A run that started just before
 * the reload is among them, though the tab never heard its id.
 */
async function reopenSaved(): Promise<IncognitoResumed | null> {
  const saved = readSaved()
  if (saved === null) return null
  try {
    return { ...saved, sessionRuns: await resumeIncognitoSession(saved.secret, saved.files) }
  } catch (error) {
    // A network error is not the end of the session: the chat comes back without the run list.
    if (!isGone(error)) return { ...saved, sessionRuns: [] }
  }
  // The session is gone on the server: so is the chat here.
  forgetSaved()
  return null
}

/** The signs of life of an open incognito tab: a heartbeat, a touch when it shows again, a leave when it closes. */
function createTabLife(tab: {
  secret: () => string | null
  files: () => number[]
  save: () => void
}) {
  let heartbeat: ReturnType<typeof setInterval> | null = null
  const touch = (): void => {
    const secret = tab.secret()
    if (secret !== null) touchSession(secret, tab.files())
  }
  const onPageHide = (): void => {
    const secret = tab.secret()
    if (secret === null) return
    tab.save()
    leaveIncognitoSessionLater(secret)
  }
  const onVisible = (): void => {
    if (document.visibilityState === 'visible') touch()
  }

  function listen(): void {
    window.addEventListener('pagehide', onPageHide)
    document.addEventListener('visibilitychange', onVisible)
    heartbeat ??= setInterval(touch, HEARTBEAT_MS)
  }

  function unlisten(): void {
    window.removeEventListener('pagehide', onPageHide)
    document.removeEventListener('visibilitychange', onVisible)
    if (heartbeat !== null) clearInterval(heartbeat)
    heartbeat = null
  }

  return { listen, unlisten }
}

/** The session this tab holds, and what a reload of the tab brings back. */
function createTabSession() {
  const active = ref(false)
  /** Bumped at every opened session, so a stale offer cannot resend into a later one. */
  const sessionId = ref(0)
  const secret = ref<string | null>(null)
  const ephemeralFileIds = ref<number[]>([])
  /** Saved memories and knowledge stay available unless the person turns them off before the first message. */
  const useSavedContext = ref(true)
  let kept: Pick<IncognitoSaved, 'transcript' | 'runs'> = { transcript: null, runs: {} }

  function save(): void {
    if (!active.value || secret.value === null) return
    const files = ephemeralFileIds.value
    writeSaved({ secret: secret.value, useSavedContext: useSavedContext.value, files, ...kept })
  }

  function open(next: IncognitoSaved): void {
    active.value = true
    sessionId.value += 1
    secret.value = next.secret
    useSavedContext.value = next.useSavedContext
    ephemeralFileIds.value = next.files
    kept = { transcript: next.transcript, runs: next.runs }
    save()
  }

  function close(): void {
    active.value = false
    secret.value = null
    ephemeralFileIds.value = []
    kept = { transcript: null, runs: {} }
    forgetSaved()
  }

  function keep(transcript: unknown, runs: Record<string, string>): void {
    if (!active.value) return
    kept = { transcript, runs }
    save()
  }

  return { active, sessionId, secret, ephemeralFileIds, useSavedContext, save, open, close, keep }
}

/** Deletes what the session made: the server drops its runs and files, and the files go by their id too. */
async function leaveSession(secret: string | null, fileIds: number[]): Promise<void> {
  await Promise.allSettled([
    ...fileIds.map((fileId) => httpClient(`/api/v1/files/${fileId}`, { method: 'DELETE' })),
    ...(secret === null ? [] : [leaveIncognitoSession(secret)]),
  ])
}

/**
 * Incognito chat session state.
 *
 * An incognito chat leaves nothing in the database. Its runs live in Redis
 * under a session that only this tab can name: a random secret kept in the
 * tab's own sessionStorage, so a reload keeps the chat and closing the tab
 * ends it. The server deletes the session with its runs and files when the
 * tab leaves, or 30 minutes after its last sign of life.
 *
 * Files made during the session (uploads, generated media, speech replies)
 * are short-lived on the server; their ids are tracked here so a sign of
 * life brings them into the session and leaving deletes them too.
 */
export const useIncognitoStore = defineStore('incognito', () => {
  const tab = createTabSession()
  const { active, secret, ephemeralFileIds, useSavedContext } = tab
  const hasEphemeralFiles = computed(() => ephemeralFileIds.value.length > 0)
  const life = createTabLife({
    secret: () => (active.value ? secret.value : null),
    files: () => ephemeralFileIds.value,
    save: tab.save,
  })

  function startSession(): void {
    if (active.value) return
    const fresh = newSecret()
    tab.open({ secret: fresh, useSavedContext: true, files: [], transcript: null, runs: {} })
    life.listen()
    // The first message opens the session too.
    touchSession(fresh, [])
  }

  /**
   * After a reload: takes back the chat this tab had, while the server still
   * keeps its session. Null when there is none, or it ended meanwhile.
   */
  async function resume(): Promise<IncognitoResumed | null> {
    if (active.value) return null
    const saved = await reopenSaved()
    if (saved === null || active.value) return null
    tab.open(saved)
    life.listen()
    return saved
  }

  function setUseSavedContext(on: boolean): void {
    if (!active.value) return
    useSavedContext.value = on
    tab.save()
  }

  /** Track a file created during the session so leaving deletes it. */
  function registerFile(fileId: number): void {
    if (!active.value || fileId <= 0 || ephemeralFileIds.value.includes(fileId)) return
    ephemeralFileIds.value.push(fileId)
    tab.save()
  }

  /**
   * Leaves the session: the server deletes its runs and files at once, and
   * this tab forgets it. Deleting is best effort here; what a failed call
   * leaves, the server removes 30 minutes after the last sign of life.
   */
  async function endSession(): Promise<void> {
    if (!active.value) return
    const leaving = secret.value
    const fileIds = [...ephemeralFileIds.value]
    tab.close()
    life.unlisten()
    await leaveSession(leaving, fileIds)
  }

  return {
    active,
    sessionId: tab.sessionId,
    secret,
    useSavedContext,
    ephemeralFileIds,
    hasEphemeralFiles,
    startSession,
    resume,
    /** Keeps what the chat view shows, so a reload of this tab brings it back. */
    keep: tab.keep,
    setUseSavedContext,
    registerFile,
    endSession,
  }
})
