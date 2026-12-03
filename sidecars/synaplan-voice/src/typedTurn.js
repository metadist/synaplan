/** The longest message a person can type into a call, in characters. */
export const TYPED_TEXT_MAX = 32_000

/** How many files one typed message can carry. */
export const TYPED_FILES_MAX = 10

const ID_PATTERN = /^[A-Za-z0-9_-]{1,64}$/

/**
 * Reads a `{ type: "text" }` frame from the client. The frame is the
 * person's own message, typed while the call runs, with the ids of files
 * they uploaded first. Nothing in it is trusted: the text is cut to plain
 * characters and a limit, the ids must be positive whole numbers, and
 * whether a file belongs to the person is decided by Synaplan, not here.
 *
 * Returns `{ id, text, fileIds }`, or `{ id, error }` when the frame cannot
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

  if (text === '' && fileIds.length === 0) return { id, error: 'invalid' }
  return { id, text, fileIds }
}

/** What the client hears back about one typed message. */
export function typedResult(id, error = null) {
  return error === null
    ? { type: 'text_result', id, accepted: true }
    : { type: 'text_result', id, accepted: false, reason: error }
}
