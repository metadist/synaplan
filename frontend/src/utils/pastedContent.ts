import { createUuid } from '@/utils/uuid'

export const PASTE_BLOCK_MIN_CHARS = 1200
export const PASTE_BLOCK_MIN_LINES = 10
/** A short multi-line address block should stay in the textarea. */
export const PASTE_BLOCK_MIN_CHARS_FOR_LINE_RULE = 400

export const PASTED_CONTENT_OPEN = '<pasted-content>'
export const PASTED_CONTENT_CLOSE = '</pasted-content>'

const PASTED_CONTENT_RE = /<pasted-content>([\s\S]*?)<\/pasted-content>/g
const PASTED_TAG_RE = /<\/?pasted-content>/g
const TYPED_SEARCH_RE = /^\s*\/search(?=\s|$)/i
/**
 * The web search command as the server reads it: at the start, in any case,
 * also as `/search@name` or behind another command, with words after it.
 */
const SEARCH_WITH_WORDS_RE = /^[\s\0]*(?:\/[a-z]+(?:@\w+)?\s+)*\/search(?:@\w+)?\s+(?=\S)/i

export interface PastedTextBlock {
  id: string
  content: string
}

export function countLines(text: string): number {
  if (text.length === 0) {
    return 0
  }
  return text.split('\n').length
}

/**
 * A long paste stands beside the field, not in it. So does a short one that
 * would ask for the web: only the person's own words do that.
 */
export function shouldBecomeBlock(text: string): boolean {
  const chars = text.length
  if (chars >= PASTE_BLOCK_MIN_CHARS || asksForTheWeb(text)) {
    return true
  }
  return chars >= PASTE_BLOCK_MIN_CHARS_FOR_LINE_RULE && countLines(text) > PASTE_BLOCK_MIN_LINES
}

/** The text without the tags of a block. Taking one out can leave another: a blank breaks that one up. */
export function sanitizePastedBody(text: string): string {
  return text.replace(PASTED_TAG_RE, '').replace(PASTED_TAG_RE, ' ')
}

/** Whether the text, sent as a message, would turn the web on. */
export function asksForTheWeb(text: string): boolean {
  return SEARCH_WITH_WORDS_RE.test(sanitizePastedBody(text))
}

/**
 * For words that are not the person's own but go into a field: what a link
 * brings or a model wrote. A command that would ask for the web is left out.
 */
export function withoutSearchCommand(text: string): string {
  return asksForTheWeb(text) ? sanitizePastedBody(text).replace(SEARCH_WITH_WORDS_RE, '') : text
}

/**
 * What an event puts into a field in one go. The keyboard of a phone inserts
 * its clipboard as if it were typed, without a paste event.
 */
export function insertedText(event: Event): string {
  const { clipboardData, data } = event as Partial<ClipboardEvent & InputEvent>
  return clipboardData?.getData('text/plain') ?? data ?? ''
}

/**
 * The pasted blocks and after them what the person typed. A command counts at
 * the start of a message only, so a typed `/search` stays in front of the
 * blocks, as one picked from the menu does. A block that starts with one does
 * not: what is pasted never asks for the web.
 */
export function wrapPastedBlocks(typed: string, blocks: PastedTextBlock[]): string {
  const own = sanitizePastedBody(typed)
  const wrapped = blocks
    .map((block) => {
      const body = sanitizePastedBody(block.content)
      return `${PASTED_CONTENT_OPEN}\n${body}\n${PASTED_CONTENT_CLOSE}`
    })
    .join('\n\n')
  if (!wrapped) {
    return own
  }

  const search = TYPED_SEARCH_RE.exec(own)
  const rest = own.slice(search?.[0].length ?? 0).trim()
  const message = rest ? `${wrapped}\n\n${rest}` : wrapped
  return search ? `/search ${message}` : message
}

export function extractPastedBlocks(raw: string): { blocks: string[]; text: string } {
  const blocks: string[] = []
  const text = raw
    .replace(PASTED_CONTENT_RE, (_match, body: string) => {
      blocks.push(body.replace(/^\n+/, '').replace(/\n+$/, ''))
      return ''
    })
    .replace(/\n{3,}/g, '\n\n')
    .trim()

  return { blocks, text }
}

/**
 * The reverse of `wrapPastedBlocks()`. The blocks stood between a command and
 * its words: one blank is left there. Without a block nothing is trimmed, so
 * a "/search " keeps waiting for its words.
 */
export function unwrapPastedBlocks(raw: string): { blocks: string[]; text: string } {
  const { blocks, text } = extractPastedBlocks(raw)
  return { blocks, text: blocks.length > 0 ? text.replace(/^(\/\w+)\s+/, '$1 ') : raw }
}

export function stripPastedBlocks(raw: string): string {
  return raw
    .replace(PASTED_CONTENT_RE, '')
    .replace(/\n{3,}/g, '\n\n')
    .trim()
}

export function createPastedBlockId(): string {
  return createUuid()
}
