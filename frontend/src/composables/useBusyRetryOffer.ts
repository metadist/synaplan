import { useChatsStore } from '@/stores/chats'
import { useIncognitoStore } from '@/stores/incognito'
import { useNotification } from './useNotification'

/**
 * The resend guard for one turn: same chat, same mode, and — incognito —
 * the same session. Captured when the turn starts; the toast outlives a
 * switch to another conversation or a later incognito session.
 */
export function busyGuard(chatId: number | undefined, incognito: boolean): () => boolean {
  const chats = useChatsStore()
  const incognitoStore = useIncognitoStore()
  const session = incognitoStore.sessionId
  return () =>
    incognito
      ? incognitoStore.active && incognitoStore.sessionId === session
      : chats.activeChatId === chatId && !incognitoStore.active
}

interface BusyInput {
  setInputText: (text: string) => void
  submitText: (text: string) => Promise<boolean>
  /** What the composer holds now, typed and pasted. */
  draftText: () => string
  /** Sends the text by itself, past what the composer holds. False when nothing can be sent now. */
  sendAlone: (text: string) => boolean
}

type Translate = (key: string) => string

/**
 * A turn the server never took (AU4): the text goes back into the composer —
 * ChatInput keeps it as the chat's draft, a pasted block as a block — unless
 * the user already wrote or pasted something newer there. The sentence offers
 * one Try again that sends the same text once more, and only while the view
 * still shows the turn's own chat and mode: the toast outlives a switch to
 * another conversation.
 */
export function busyRefused(
  text: string,
  t: Translate,
  input: BusyInput | null | undefined,
  isCurrent: () => boolean
): void {
  const restored = !input?.draftText().trim()
  if (restored) {
    input?.setInputText(text)
  }
  const asDraft = input?.draftText()

  function tryAgain(): void {
    if (!input || !isCurrent()) return
    // Untouched in the composer, the text goes as it stands there.
    if (restored && input.draftText() === asDraft) {
      void input.submitText(text)
      return
    }
    // What the composer holds now is the next message, with its own tools and
    // files. As long as nothing can be sent, the text stays on offer.
    if (!input.sendAlone(text)) offer('chatError.busyKeptDraft')
  }

  function offer(message: string): void {
    let taken = false
    useNotification().push({
      type: 'warning',
      message: t(message),
      duration: 15000,
      action: {
        label: t('chatError.busyTryAgain'),
        // A double click sends the text once.
        onClick: () => {
          if (taken) return
          taken = true
          tryAgain()
        },
      },
    })
  }

  offer(restored ? 'chatError.busyNotSent' : 'chatError.busyKeptDraft')
}
