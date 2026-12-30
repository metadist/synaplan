/**
 * The events after which the server sends nothing more for a turn. A message
 * that has to wait ends its stream too: a worker answers it later. One for the
 * other people in the chat gets no answer.
 */
const ENDS_TURN: ReadonlySet<string> = new Set([
  'complete',
  'error',
  'message_waiting',
  'message_stored',
])

export function endsTurn(status: string | undefined): boolean {
  return status !== undefined && ENDS_TURN.has(status)
}
