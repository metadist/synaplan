import type { ChatKind } from './chatKind'

type Translate = (key: string, named?: Record<string, unknown>) => string
type ListedChat = { id: number; kind: ChatKind }

/**
 * What the dialog asks before a chat goes. What a website visitor uploaded
 * goes with it; the files of the account itself stay in the file manager.
 */
export function deleteChatMessage(t: Translate, chats: ListedChat[], id: number): string {
  return t(hasVisitor(chats, [id]) ? 'chat.deleteVisitorConfirm' : 'chat.deleteConfirm')
}

/** The same question for several chats at once. */
export function deleteChatsMessage(t: Translate, chats: ListedChat[], ids: number[]): string {
  const question = t('chat.browser.deleteMultipleConfirm', { count: ids.length })
  return hasVisitor(chats, ids)
    ? `${question} ${t('chat.browser.deleteMultipleVisitorFiles')}`
    : question
}

function hasVisitor(chats: ListedChat[], ids: number[]): boolean {
  return chats.some((chat) => chat.kind === 'widget' && ids.includes(chat.id))
}
