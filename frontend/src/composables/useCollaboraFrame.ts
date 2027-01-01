import { onScopeDispose, ref, type Ref } from 'vue'

/** `failed`: Collabora could not open the document. `closed`: it ended the session by itself. */
export type CollaboraState = 'loading' | 'ready' | 'failed' | 'closed'

export interface CollaboraAccess {
  token: string
  /** Unix time in milliseconds */
  expiresAt: number
}

interface CollaboraMessage {
  MessageId: string
  Values: Record<string, unknown>
}

/** Collabora warns the person 15 minutes before the end, so the next access has to be there earlier. */
const RENEW_BEFORE_MS = 20 * 60 * 1000
const SAVE_TIMEOUT_MS = 30 * 1000

function parse(data: unknown): CollaboraMessage | null {
  if (typeof data !== 'string') return null
  try {
    const message = JSON.parse(data) as Partial<CollaboraMessage> | null
    if (typeof message?.MessageId !== 'string') return null
    return { MessageId: message.MessageId, Values: message.Values ?? {} }
  } catch {
    return null
  }
}

/**
 * Talks with the Collabora editor in an iframe. This is the one place that
 * knows its message names. Checked against CODE 26.04.7.1.
 *
 * @param origin the origin Collabora is loaded from; empty until it is known
 * @param renew  fetches the next access while the document stays open
 * @param onClose the person closed the editor with its own button
 */
export function useCollaboraFrame(options: {
  frame: Ref<HTMLIFrameElement | null>
  origin: Ref<string>
  renew: () => Promise<CollaboraAccess>
  onClose: () => void
}) {
  const state = ref<CollaboraState>('loading')
  const isModified = ref(false)
  const isSaving = ref(false)

  let running: Promise<boolean> | null = null
  let saved: ((success: boolean) => void) | null = null
  let saveTimer: ReturnType<typeof setTimeout> | undefined
  let renewTimer: ReturnType<typeof setTimeout> | undefined
  let isRenewing = false

  function post(id: string, values: Record<string, unknown> = {}): void {
    if (!options.origin.value) return
    options.frame.value?.contentWindow?.postMessage(
      JSON.stringify({ MessageId: id, SendTime: Date.now(), Values: values }),
      options.origin.value
    )
  }

  function finishSave(success: boolean): void {
    clearTimeout(saveTimer)
    isSaving.value = false
    saved?.(success)
    saved = null
    running = null
  }

  /** Resolves with false when Collabora could not save, or does not answer. */
  function save(): Promise<boolean> {
    if (!isModified.value) return Promise.resolve(true)
    if (state.value !== 'ready') return Promise.resolve(false)
    running ??= new Promise((resolve) => {
      saved = resolve
      isSaving.value = true
      saveTimer = setTimeout(() => finishSave(false), SAVE_TIMEOUT_MS)
      post('Action_Save', { DontTerminateEdit: true, DontSaveIfUnmodified: true, Notify: true })
    })
    return running
  }

  /** Call it once the access of the page is known. Renews it for as long as the editor is open. */
  function keepAccess(access: CollaboraAccess): void {
    clearTimeout(renewTimer)
    renewTimer = setTimeout(
      () => void renewAccess(),
      Math.max(access.expiresAt - Date.now() - RENEW_BEFORE_MS, 60 * 1000)
    )
  }

  async function renewAccess(): Promise<void> {
    if (isRenewing) return
    isRenewing = true
    try {
      const access = await options.renew()
      post('Reset_Access_Token', { token: access.token, ttl: String(access.expiresAt) })
      keepAccess(access)
    } catch {
      // Collabora asks again every two minutes until the access ends.
    } finally {
      isRenewing = false
    }
  }

  function onMessage(event: MessageEvent): void {
    if (
      !options.origin.value ||
      event.origin !== options.origin.value ||
      event.source !== options.frame.value?.contentWindow
    ) {
      return
    }
    const message = parse(event.data)
    if (!message) return
    const values = message.Values
    switch (message.MessageId) {
      case 'App_LoadingStatus':
        // It answers nothing before it heard that the page listens.
        if (values.Status === 'Frame_Ready') post('Host_PostmessageReady')
        if (values.Status === 'Document_Loaded') state.value = 'ready'
        if (values.Status === 'Failed') state.value = 'failed'
        break
      case 'Action_Load_Resp':
        if (values.success === false) state.value = 'failed'
        break
      case 'Doc_ModifiedStatus':
        isModified.value = values.Modified === true
        break
      case 'Action_Save_Resp':
        finishSave(values.success === true)
        break
      case 'App_TokenExpiring':
        void renewAccess()
        break
      case 'Session_Closed':
        state.value = 'closed'
        finishSave(false)
        break
      case 'UI_Close':
        options.onClose()
        break
    }
  }

  function restart(): void {
    state.value = 'loading'
    isModified.value = false
    finishSave(false)
  }

  window.addEventListener('message', onMessage)
  onScopeDispose(() => {
    window.removeEventListener('message', onMessage)
    clearTimeout(renewTimer)
    finishSave(false)
  })

  return { state, isModified, isSaving, post, save, keepAccess, restart }
}
