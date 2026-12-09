import type { Part } from '@/stores/history'

/**
 * Whether a stopped answer has anything worth keeping. A thought alone is
 * not: with no word of the answer under it, the answer said nothing.
 */
export function hasAnswerContent(parts: Part[]): boolean {
  return parts.some(
    (part) =>
      part.type !== 'thinking' && (part.type !== 'text' || (part.content ?? '').trim() !== '')
  )
}
