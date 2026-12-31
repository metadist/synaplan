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

export function shouldBecomeBlock(text: string): boolean {
  const chars = text.length
  if (chars >= PASTE_BLOCK_MIN_CHARS) {
    return true
  }
  return chars >= PASTE_BLOCK_MIN_CHARS_FOR_LINE_RULE && countLines(text) > PASTE_BLOCK_MIN_LINES
}

export function sanitizePastedBody(text: string): string {
  return text.replace(PASTED_TAG_RE, '')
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

export function stripPastedBlocks(raw: string): string {
  return raw
    .replace(PASTED_CONTENT_RE, '')
    .replace(/\n{3,}/g, '\n\n')
    .trim()
}

export function createPastedBlockId(): string {
  return createUuid()
}
