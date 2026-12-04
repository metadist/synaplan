/** The longest message a person can type into a call, in characters. */
export const TYPED_TEXT_MAX = 32_000

/** How many files one typed message can carry. */
export const TYPED_FILES_MAX = 10

/** The longest passage a typed message can quote, in characters. */
export const TYPED_QUOTE_MAX = 1000

/** The longest name of a knowledge folder. */
export const TYPED_FOLDER_MAX = 128

const ID_PATTERN = /^[A-Za-z0-9_-]{1,64}$/
const CONTROL_CHARACTERS = /[\u0000-\u001f\u007f]/

/**
 * The passage the person quoted from the chat, and the message it is from.
 * Returns the quote, null when there is none, or undefined when it is unusable.
 */
function readQuote(value) {
  if (value === undefined || value === null) return null
  if (typeof value !== 'object' || Array.isArray(value) || typeof value.text !== 'string') return undefined
  const text = value.text.replace(/\u0000/g, '').trim()
  if (text === '' || [...text].length > TYPED_QUOTE_MAX) return undefined
  if (value.messageId === undefined || value.messageId === null) return { text }
  if (!Number.isSafeInteger(value.messageId) || value.messageId <= 0) return undefined
  return { text, messageId: value.messageId }
}

/** The knowledge folder picked in the composer; same three outcomes as the quote. */
function readFolder(value) {
  if (value === undefined || value === null || value === '') return null
  if (typeof value !== 'string' || value.length > TYPED_FOLDER_MAX || CONTROL_CHARACTERS.test(value)) return undefined
  return value
}

/**
 * Reads a `{ type: "text" }` frame from the client. The frame is the
 * person's own message, typed while the call runs, with the ids of files
 * they uploaded first. Nothing in it is trusted: the text is cut to plain
 * characters and a limit, the ids must be positive whole numbers, and
 * whether a file belongs to the person is decided by Synaplan, not here.
 * The same holds for a quoted message and a knowledge folder.
 *
 * Returns `{ id, text, fileIds }`, with `quote` and `folder` when given, or `{ id, error }` when the frame cannot
 * be used. `id` is the client's own handle for its answer and may be empty.
 */
export function readTypedTurn(message) {
  const id = typeof message?.id === 'string' && ID_PATTERN.test(message.id) ? message.id : ''
  const raw = typeof message?.text === 'string' ? message.text : ''
  const text = raw.replace(/\u0000/g, '').trim()
  if ([...text].length > TYPED_TEXT_MAX) return { id, error: 'too_long' }

  const listed = message?.fileIds ?? []
  if (!Array.isArray(listed) || listed.length > TYPED_FILES_MAX) return { id, error: 'invalid' }
  const fileIds = []
  for (const value of listed) {
    if (!Number.isSafeInteger(value) || value <= 0) return { id, error: 'invalid' }
    if (!fileIds.includes(value)) fileIds.push(value)
  }

  const quote = readQuote(message?.quote)
  const folder = readFolder(message?.folder)
  if (quote === undefined || folder === undefined) return { id, error: 'invalid' }

  if (text === '' && fileIds.length === 0) return { id, error: 'invalid' }
  return { id, text, fileIds, ...(quote ? { quote } : {}), ...(folder ? { folder } : {}) }
}

/** What the client hears back about one typed message. */
export function typedResult(id, error = null) {
  return error === null
    ? { type: 'text_result', id, accepted: true }
    : { type: 'text_result', id, accepted: false, reason: error }
}
