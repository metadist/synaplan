import { defineStore } from 'pinia'
import { ref, computed } from 'vue'
import { ApiError, httpClient } from '@/services/api/httpClient'
import {
  leaveIncognitoSession,
  leaveIncognitoSessionLater,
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
  const active = ref(false)
  /** Bumped at every startSession, so a stale offer cannot resend into a later session. */
  const sessionId = ref(0)
  const secret = ref<string | null>(null)
  const ephemeralFileIds = ref<number[]>([])
  /** Saved memories and knowledge stay available unless the person turns them off before the first message. */
  const useSavedContext = ref(true)
  let transcript: unknown = null
  let runs: Record<string, string> = {}
  let heartbeat: ReturnType<typeof setInterval> | null = null

  const hasEphemeralFiles = computed(() => ephemeralFileIds.value.length > 0)

  function save(): void {
    if (!active.value || secret.value === null) return
    const saved: IncognitoSaved = {
      secret: secret.value,
      useSavedContext: useSavedContext.value,
      files: ephemeralFileIds.value,
      transcript,
      runs,
    }
    try {
      storage()?.setItem(STORAGE_KEY, JSON.stringify(saved))
    } catch {
      // A full or blocked storage only costs the reload: the session goes on.
    }
  }

  function forget(): void {
    try {
      storage()?.removeItem(STORAGE_KEY)
    } catch {
      // Nothing was stored.
    }
  }

  async function touch(resume = false): Promise<boolean> {
    if (secret.value === null) return false
    try {
      await touchIncognitoSession(secret.value, ephemeralFileIds.value, resume)
      return true
    } catch (error) {
      // 404: the session ended (or belongs to another account): nothing comes back.
      return !(error instanceof ApiError && error.status === 404)
    }
  }

  const onPageHide = (): void => {
    if (!active.value || secret.value === null) return
    save()
    leaveIncognitoSessionLater(secret.value)
  }

  const onVisible = (): void => {
    if (active.value && document.visibilityState === 'visible') void touch()
  }

  function listen(): void {
    window.addEventListener('pagehide', onPageHide)
    document.addEventListener('visibilitychange', onVisible)
    heartbeat ??= setInterval(() => void touch(), HEARTBEAT_MS)
  }

  function unlisten(): void {
    window.removeEventListener('pagehide', onPageHide)
    document.removeEventListener('visibilitychange', onVisible)
    if (heartbeat !== null) clearInterval(heartbeat)
    heartbeat = null
  }

  function startSession(): void {
    if (active.value) return
    active.value = true
    sessionId.value += 1
    secret.value = newSecret()
    useSavedContext.value = true
    ephemeralFileIds.value = []
    transcript = null
    runs = {}
    listen()
    save()
    void touchIncognitoSession(secret.value, []).catch(() => {
      // The first message opens the session too; the next sign of life tries again.
    })
  }

  /**
   * After a reload: takes back the chat this tab had, while the server still
   * keeps its session. Null when there is none, or it ended meanwhile.
   */
  async function resume(): Promise<IncognitoSaved | null> {
    const saved = readSaved()
    if (saved === null) return null
    secret.value = saved.secret
    ephemeralFileIds.value = saved.files
    if (!(await touch(true))) {
      // The session is gone on the server: so is the chat here.
      secret.value = null
      ephemeralFileIds.value = []
      forget()
      return null
    }
    active.value = true
    sessionId.value += 1
    useSavedContext.value = saved.useSavedContext
    transcript = saved.transcript
    runs = saved.runs
    listen()
    return saved
  }

  /** Keeps what the chat view shows, so a reload of this tab brings it back. */
  function keep(nextTranscript: unknown, nextRuns: Record<string, string>): void {
    if (!active.value) return
    transcript = nextTranscript
    runs = nextRuns
    save()
  }

  function setUseSavedContext(on: boolean): void {
    if (!active.value) return
    useSavedContext.value = on
    save()
  }

  /** Track a file created during the session so leaving deletes it. */
  function registerFile(fileId: number): void {
    if (!active.value || fileId <= 0) return
    if (!ephemeralFileIds.value.includes(fileId)) {
      ephemeralFileIds.value.push(fileId)
      save()
    }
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
    active.value = false
    secret.value = null
    ephemeralFileIds.value = []
    transcript = null
    runs = {}
    unlisten()
    forget()

    await Promise.allSettled([
      ...fileIds.map((fileId) => httpClient(`/api/v1/files/${fileId}`, { method: 'DELETE' })),
      ...(leaving === null ? [] : [leaveIncognitoSession(leaving)]),
    ])
  }

  return {
    active,
    sessionId,
    secret,
    useSavedContext,
    ephemeralFileIds,
    hasEphemeralFiles,
    startSession,
    resume,
    keep,
    setUseSavedContext,
    registerFile,
    endSession,
  }
})
