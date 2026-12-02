export const PREAMBLE_HOLD_MS = 1000

/**
 * Keeps the words the voice only says to bridge a wait out of the chat.
 *
 * Around a question for Synaplan the voice speaks more than the answer:
 * "One moment." before it asks, and for a picture, video or document a
 * sentence that it is being made. The caller should hear those, but the chat
 * should hold the answer only. Nothing changes in the audio.
 *
 * - What the assistant says between `asked()` and `answered()` is not passed.
 * - A sentence it started just before `asked()` is taken back: `retract()`
 *   tells the client to drop the open bubble. A finished sentence waits
 *   `holdMs` for that reason before it is passed as final.
 * - After `answered(true)` the reply is a notice about something Synaplan
 *   made, which the chat shows as its own row. It is not passed either.
 *
 * A turn the caller has spoken after is an earlier reply, never a bridge: it
 * is passed, so an answer cannot get lost here. The worst case of a wrong
 * guess is a bridge sentence that stays in the chat.
 *
 * `pass` receives { role: 'assistant', text, final }.
 */
export function createSpokenReply({ pass, retract, holdMs = PREAMBLE_HOLD_MS }) {
  let waiting = false
  let hiding = false
  /** What the open turn held when the notice was announced. */
  let notice = ''
  /** The start of the open turn that is not shown. */
  let skip = ''
  /** The open turn as the provider sends it, and the part of it on the client. */
  let raw = ''
  let shown = ''
  let fresh = true
  let held = null

  const release = () => {
    if (!held) return
    clearTimeout(held.timer)
    const text = held.text
    held = null
    pass({ role: 'assistant', text, final: true })
  }

  const takeBack = () => {
    if (shown !== '') retract()
    shown = ''
  }

  /** Ends the visible part of the open turn; the rest of that turn is hidden. */
  const closeShown = () => {
    if (shown === '') return
    if (fresh) {
      takeBack()
    } else {
      const text = shown
      shown = ''
      pass({ role: 'assistant', text, final: true })
    }
    skip = raw
  }

  const endTurn = () => {
    skip = ''
    raw = ''
    shown = ''
    fresh = true
  }

  const hidden = (turn) => {
    if (!turn.final) {
      skip = turn.text
      raw = turn.text
      return
    }
    if (hiding && !waiting && turn.text !== notice) hiding = false
    takeBack()
    endTurn()
  }

  const visible = (turn) => {
    let text = turn.text
    if (skip !== '') {
      if (text.startsWith(skip)) text = text.slice(skip.length).trim()
      else skip = ''
    }
    raw = turn.text
    if (!turn.final) {
      if (text === '') return
      shown = text
      pass({ role: 'assistant', text, final: false })
      return
    }
    if (text === '') {
      takeBack()
      endTurn()
      return
    }
    const open = shown !== ''
    const wasFresh = fresh
    endTurn()
    if (holdMs <= 0) {
      pass({ role: 'assistant', text, final: true })
      return
    }
    held = { text, open, fresh: wasFresh, timer: setTimeout(release, holdMs) }
  }

  return {
    /** A transcript piece or finished turn of the assistant. */
    turn(turn) {
      release()
      if (raw === '') fresh = true
      if (waiting || hiding) hidden(turn)
      else visible(turn)
    },
    /** The caller said something: what the assistant said before is a reply. */
    callerSpoke() {
      fresh = false
      if (held) held.fresh = false
    },
    /** Synaplan is asked now. */
    asked() {
      if (held && held.fresh) {
        clearTimeout(held.timer)
        if (held.open) retract()
        held = null
      }
      release()
      closeShown()
      waiting = true
      hiding = false
    },
    /** Synaplan's answer goes to the voice. `made` is true for a picture, video or document. */
    answered(made = false) {
      if (!waiting) {
        if (!made || hiding) return
        closeShown()
      }
      waiting = false
      hiding = made
      notice = made ? raw : ''
    },
    /** Passes a finished turn that still waits. */
    end() {
      release()
    },
  }
}
