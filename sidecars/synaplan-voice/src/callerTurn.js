export const CALLER_HOLD_MS = 20000

const joined = (held, text) => (held === '' ? text : `${held} ${text}`.replace(/\s+([,.;:!?])/g, '$1'))

/**
 * Keeps everything the caller says in one message until the assistant
 * answers it.
 *
 * A provider closes a spoken turn on every pause, so one thought can arrive
 * as several finished turns. Those are held and shown as one growing
 * message. The message is finished and stored when the assistant answers:
 * a new reply starts, a reply ends, or Synaplan is asked. A reply the
 * caller talked over is not an answer, so it does not close the message.
 * A message nobody answered is stored after `holdMs` without a new word,
 * and the session stores it when the call ends.
 *
 * `emit` receives { role, text, final } for the client; `store` receives
 * each finished turn once.
 */
export function createCallerTurn({ emit, store, holdMs = CALLER_HOLD_MS }) {
  let held = ''
  let open = ''
  let replyOpen = false
  let talkedOver = false
  let timer = null

  const text = () => (open === '' ? held : joined(held, open))

  const flush = () => {
    clearTimeout(timer)
    timer = null
    if (held === '') return
    const whole = held
    held = ''
    emit({ role: 'user', text: whole, final: true })
    store('user', whole)
    if (open !== '') emit({ role: 'user', text: open, final: false })
  }

  const hold = () => {
    clearTimeout(timer)
    timer = holdMs > 0 ? setTimeout(flush, holdMs) : null
  }

  const caller = (turn) => {
    if (turn.final) {
      held = joined(held, turn.text)
      open = ''
    } else {
      open = turn.text
    }
    emit({ role: 'user', text: text(), final: false })
    hold()
  }

  const assistant = (turn) => {
    if (!replyOpen) {
      flush()
      talkedOver = false
    }
    replyOpen = !turn.final
    if (turn.final && !talkedOver) flush()
    if (turn.final) talkedOver = false
    emit({ role: 'assistant', text: turn.text, final: turn.final, ...(turn.answer ? { answer: true } : {}) })
    if (turn.final) store('assistant', turn.text)
  }

  return {
    /** A transcript piece or finished turn from the provider. */
    turn(turn) {
      if (turn.role === 'user') caller(turn)
      else assistant(turn)
    },
    /** The caller started to speak while a reply was running. */
    spokeOver() {
      if (replyOpen) talkedOver = true
    },
    /** The open reply was taken back: it does not count as an answer. */
    dropped() {
      replyOpen = false
      talkedOver = false
    },
    /** Synaplan is asked now: what was said so far is the question. */
    asked() {
      flush()
    },
    /** What the caller has said and nobody has answered yet. */
    text,
    /** Hands back what is not stored yet and stops the timer. */
    end() {
      clearTimeout(timer)
      timer = null
      const rest = text()
      held = ''
      open = ''
      return rest
    },
  }
}
