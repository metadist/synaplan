import { useChatsStore } from '@/stores/chats'
import { forgetSearchRecent } from './useSearchRecents'

/**
 * Drops the "Recently opened" entry of a chat the chats store lets go of:
 * a chat the server answered with 404 or 403 when it was opened (deleted
 * elsewhere, or no longer shared), and a chat deleted here. `deleteChat`
 * swallows its errors, so a delete counts only when the chat was listed and
 * is gone afterwards; any other case is caught on the next open instead.
 * Call it from a component's setup: the subscription ends with it.
 */
export function useForgetGoneChats(): void {
  const store = useChatsStore()
  const listed = (chatId: number) => store.chats.some((chat) => chat.id === chatId)

  store.$onAction(({ name, args, after }) => {
    if (name === 'releaseUnavailableChat') {
      forgetSearchRecent(`chat:${args[0]}`)
      return
    }
    if (name !== 'deleteChat') return
    const chatId = args[0]
    if (!listed(chatId)) return
    after(() => {
      if (!listed(chatId)) forgetSearchRecent(`chat:${chatId}`)
    })
  })
}
