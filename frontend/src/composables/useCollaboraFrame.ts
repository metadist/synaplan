import { onScopeDispose, ref, type Ref } from 'vue'
import { useCollaboraAccess } from '@/composables/collabora/useCollaboraAccess'
import { useCollaboraSave } from '@/composables/collabora/useCollaboraSave'

/** `failed`: Collabora could not open the document. `closed`: it ended the session by itself. */
export type CollaboraState = 'loading' | 'ready' | 'failed' | 'closed'

export interface CollaboraAccess {
  token: string
  /** Unix time in milliseconds */
  expiresAt: number
}

export type PostToCollabora = (id: string, values?: Record<string, unknown>) => void

interface CollaboraMessage {
  MessageId: string
  Values: Record<string, unknown>
}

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
 * Talks with the Collabora editor in an iframe. Together with the two parts in
 * `collabora/` this is the one place that knows its message names. Checked
 * against CODE 26.04.7.1.
 *
 * @param origin the origin Collabora is loaded from; empty until it is known
 * @param renew  fetches the next access while the document stays open
 * @param onClose the person used the "Close" of the editor itself; it stays open until the page closes it
 */
export function useCollaboraFrame(options: {
  frame: Ref<HTMLIFrameElement | null>
  origin: Ref<string>
  renew: () => Promise<CollaboraAccess>
  onClose: () => void
}) {
  const state = ref<CollaboraState>('loading')

  const post: PostToCollabora = (id, values = {}) => {
    if (!options.origin.value) return
    options.frame.value?.contentWindow?.postMessage(
      JSON.stringify({ MessageId: id, SendTime: Date.now(), Values: values }),
      options.origin.value
    )
  }

  const saving = useCollaboraSave(state, post)
  const access = useCollaboraAccess(options.frame, options.renew, post)

  function onLoading(status: unknown): void {
    if (status === 'Frame_Ready') {
      // It answers nothing before it heard that the page listens.
      post('Host_PostmessageReady')
      // By default its own "Close" ends the document at once, with the last changes unsaved.
      post('Disable_Default_UIAction', { action: 'UI_Close', disable: true })
    }
    if (status === 'Document_Loaded') state.value = 'ready'
    if (status === 'Failed') state.value = 'failed'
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
        onLoading(values.Status)
        break
      case 'Action_Load_Resp':
        if (values.success === false) state.value = 'failed'
        break
      case 'Doc_ModifiedStatus':
        saving.onModified(values.Modified === true)
        break
      case 'Action_Save_Resp':
        saving.onAnswer(values)
        break
      case 'Doc_LastModifiedTime':
        saving.onStored()
        break
      case 'App_TokenExpiring':
      case 'App_TokenExpired':
        void access.renew()
        break
      case 'Session_Closed':
        state.value = 'closed'
        saving.giveUp()
        break
      case 'UI_Close':
        options.onClose()
        break
    }
  }

  function stop(): void {
    access.stop()
    saving.giveUp()
  }

  function restart(): void {
    stop()
    state.value = 'loading'
    saving.onModified(false)
  }

  window.addEventListener('message', onMessage)
  onScopeDispose(() => {
    window.removeEventListener('message', onMessage)
    stop()
  })

  return {
    state,
    isModified: saving.isModified,
    isSaving: saving.isSaving,
    save: saving.save,
    keepAccess: access.keep,
    restart,
  }
}
