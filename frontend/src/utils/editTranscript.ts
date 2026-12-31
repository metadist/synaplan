import type { Message, Part } from '@/stores/history'
import {
  dropSearchCommand,
  isPlainWebSearch,
  isWebSearch,
  sanitizePastedBody,
  wrapPastedBlocks,
} from '@/utils/pastedContent'

/** Joined text the user bubble shows. An edit replaces this, not file parts. */
export function questionText(parts: Part[]): string {
  return parts
    .filter((part) => part.type === 'text')
    .map((part) => part.content || '')
    .join('\n')
}

/**
 * A question as it was sent, or as it is worded now: the text and the pasted
 * blocks beside it, still marked as pasted. A `/search` in one of them is
 * nobody's command, whichever way the question goes out again.
 */
export function questionAsSent(parts: Part[], text = questionText(parts)): string {
  const pasted = parts.filter((part) => part.type === 'pastedText')
  return wrapPastedBlocks(
    text,
    pasted.map((part) => ({ id: part.partId ?? '', content: part.content ?? '' }))
  )
}

/**
 * Reading an older format, or taking a pasted block out, can leave a `/search`
 * at the start of a question that was not sent as one. It goes: sent again,
 * the question would turn the web on. What still begins as it was stored is
 * read as it was then, and a plain `/search` is the person's own.
 */
export function withoutUncoveredSearch(parts: Part[], stored: string): Part[] {
  const again = questionAsSent(parts)
  if (stored.startsWith(again) || isPlainWebSearch(stored) || !isWebSearch(again)) return parts
  // The tags go first, as on sending: one of them can hide the command.
  const content = dropSearchCommand(sanitizePastedBody(questionText(parts)))
  const others = parts.filter((part) => part.type !== 'text')
  return content ? [...others, { type: 'text', content }] : others
}

export function attachmentIdsForEdit(files: { id: number }[] | undefined): number[] {
  return (files ?? []).map((file) => file.id).filter((id) => Number.isFinite(id) && id > 0)
}

function withQuestionText(parts: Part[], text: string): Part[] {
  const kept = parts.filter((part) => part.type !== 'text')
  return [{ type: 'text', content: text }, ...kept]
}

/**
 * The saved wording replaces the question in place, and the branch that
 * belonged to the previous wording leaves the visible transcript. The stream
 * that follows appends the new answer and sends this same string, so that
 * answer belongs to the text on screen.
 */
export function transcriptAfterSavedEdit(
  messages: Message[],
  editedId: string,
  text: string
): Message[] {
  const index = messages.findIndex((message) => message.id === editedId)
  if (index < 0 || messages[index].role !== 'user') return messages

  const edited: Message = {
    ...messages[index],
    parts: withQuestionText(messages[index].parts, text),
  }

  return [...messages.slice(0, index), edited]
}

/**
 * Again must not reload: a reload while the next Again opens replaces the
 * bubble and closes its model list. An edit reloads after the link so the
 * stepper matches the rows the server kept, and only while that chat is
 * still the one on screen.
 */
export function shouldReloadTranscriptAfterVersionLink(input: {
  kind: 'again' | 'edit'
  incognito: boolean
  editedChatId: number | null | undefined
  activeChatId: number | null | undefined
}): boolean {
  return (
    input.kind === 'edit' &&
    !input.incognito &&
    input.editedChatId != null &&
    input.editedChatId === input.activeChatId
  )
}
