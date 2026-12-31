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
const COMMAND_BEFORE_BLOCK_RE = /^\/\w+ (?=<pasted-content>)/
/**
 * The web search command as the server reads it: at the start, in any case,
 * also as `/search@name` or behind another command. It takes words after it,
 * and a blank that the server does not trim counts as one: a no-break space.
 */
const SEARCH_WITH_WORDS_RE =
  /^[\s\0]*(?:\/[a-z]+(?:@\w+)?[\s\0]+)*\/search(?:@\w+)?[\s\0]+(?=[^ \t-\v\r\0])/i
/** The same command beyond doubt: nothing in front of it, a word right behind it. */
const PLAIN_SEARCH_RE = /^\/search[ \t\r\n]+[^\s\0]/i
const SEARCH_RE = /^[\s\0]*(?:\/[a-z]+(?:@\w+)?[\s\0]+)*\/search(?:@\w+)?(?:[\s\0]+|$)/i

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

/** A long paste stands beside the field, not in it. */
export function shouldBecomeBlock(text: string): boolean {
  const chars = text.length
  if (chars >= PASTE_BLOCK_MIN_CHARS) {
    return true
  }
  return chars >= PASTE_BLOCK_MIN_CHARS_FOR_LINE_RULE && countLines(text) > PASTE_BLOCK_MIN_LINES
}

/** The text without the tags of a block. Taking one out can leave another: a blank breaks that one up. */
export function sanitizePastedBody(text: string): string {
  return text.replace(PASTED_TAG_RE, '').replace(PASTED_TAG_RE, ' ')
}

/**
 * Whether the server can read this message as a web search: true for every one
 * that it does. In a pasted block it reads no command.
 */
export function isWebSearch(message: string): boolean {
  return SEARCH_WITH_WORDS_RE.test(message)
}

/** Whether the server certainly reads this message as a web search. */
export function isPlainWebSearch(message: string): boolean {
  return PLAIN_SEARCH_RE.test(message)
}

/** Whether the text, sent as a message, would turn the web on. */
export function asksForTheWeb(text: string): boolean {
  return isWebSearch(sanitizePastedBody(text))
}

/** The text without the command at its start, whether words follow it or not. */
export function dropSearchCommand(text: string): string {
  return text.replace(SEARCH_RE, '')
}

/**
 * For words that are not the person's own but go into a field: what a link
 * brings or a model wrote. A command that would ask for the web is left out.
 */
export function withoutSearchCommand(text: string): string {
  return asksForTheWeb(text) ? dropSearchCommand(sanitizePastedBody(text)) : text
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
 * Whether an event would turn the message into a web search: the command
 * comes in with it, and it stands at the start of the field then. Anywhere
 * else in a text it is a word like any other.
 */
export function insertsWebSearch(event: Event): boolean {
  const text = insertedText(event)
  if (!asksForTheWeb(text)) return false
  const field = event.target
  if (!(field instanceof HTMLTextAreaElement)) return true
  const { value, selectionStart, selectionEnd } = field
  return asksForTheWeb(value.slice(0, selectionStart) + text + value.slice(selectionEnd))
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
 * The reverse of `wrapPastedBlocks()`: a command that stood in front of the
 * blocks has its words behind it again. Without a block nothing is trimmed,
 * so a "/search " keeps waiting for its words.
 */
export function unwrapPastedBlocks(raw: string): { blocks: string[]; text: string } {
  const command = COMMAND_BEFORE_BLOCK_RE.exec(raw)?.[0] ?? ''
  const { blocks, text } = extractPastedBlocks(raw.slice(command.length))
  return { blocks, text: blocks.length > 0 ? `${command}${text}`.trim() : raw }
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
