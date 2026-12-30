import type { QuotedReference } from '@/composables/useMessageQuoting'
import type { Message } from '@/stores/history'

/** The answer stands in the chat: its first words say which one is meant. */
const MAX_LENGTH = 200

/** The first words of an answer without its markup. */
function plainStart(markdown: string): string {
  const plain = markdown
    .replace(/<think>[\s\S]*?<\/think>/g, ' ')
    .replace(/^\s*(?:```|~~~).*$/gm, ' ')
    .replace(/!?\[([^\]]*)\]\([^)]*\)/g, '$1')
    .replace(/^\s*(?:#{1,6}|>|[-*+]|\|)\s+/gm, '')
    .replace(/\*\*|__|`/g, '')
    .replace(/\s+/g, ' ')
    .trim()
  return plain.length > MAX_LENGTH ? `${plain.slice(0, MAX_LENGTH - 1)}…` : plain
}

/** What a reply to this answer quotes. One without words, like a picture, is called `fallback`. */
export function quoteOfAnswer(message: Message, fallback: string): QuotedReference {
  const text = message.parts
    .filter((part) => part.type === 'text')
    .map((part) => part.content ?? '')
    .join('\n')
  return {
    text: plainStart(text) || fallback,
    messageId: message.backendMessageId,
    role: message.role,
  }
}
