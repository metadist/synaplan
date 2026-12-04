export const TURN_SETTLE_MS = 1500

/** How long after the caller's last word a short sound still counts as overlapping them. */
export const ASIDE_OVERLAP_MS = 1200
const ASIDE_WORDS = 2
const ASIDE_LETTERS = 12

/** "Mm-hm.", "Ja.", "Okay" or a lone full stop: short enough to be a listening sound. */
export function isListeningSound(text) {
  const words = spokenText(text).split(/\s+/).filter((word) => /\p{L}/u.test(word))
  const letters = words.join('').replace(/[^\p{L}]/gu, '').length
  return words.length <= ASIDE_WORDS && letters <= ASIDE_LETTERS
}

const otherRole = (role) => (role === 'user' ? 'assistant' : 'user')

/** Drops sound tags such as "[hum]" or "[burp]" that are not words. */
export function spokenText(text) {
  return String(text ?? '')
    .replace(/\[[^\]\n]{1,32}\]/g, ' ')
    .replace(/[ \t]{2,}/g, ' ')
    .trim()
}

/**
 * Builds one transcript turn per speaker from provider pieces, so the chat
 * shows one growing message per turn.
 *
 * Full-duplex providers interleave the caller's and the assistant's words,
 * and an echo of the reply can reach the microphone. A speaker change alone
 * therefore does not end a turn. A turn ends when the provider says so, when
 * the call ends, or when the other speaker talks after this one has been
 * quiet for TURN_SETTLE_MS. A finished assistant reply also closes the
 * caller's open sentence, so what they say next is a new message instead of
 * being written back into the sentence the reply answered. Providers that
 * close every turn themselves pass autoCommit false and only end turns
 * explicitly.
 *
 * A full-duplex voice also makes listening sounds ("mm-hm") while the caller
 * talks, and the provider transcribes them like any other word without
 * marking them. With `backchannels` on, a short sound that starts while the
 * caller is talking is held back: it is dropped when the caller keeps
 * talking, and becomes a reply when the voice goes on or the caller stays
 * quiet for ASIDE_OVERLAP_MS.
 *
 * emit receives { role, text, final }: a partial for every piece, then one
 * final with the whole turn.
 */
export function createTurnAssembler(emit, {
  now = () => Date.now(),
  settleMs = TURN_SETTLE_MS,
  autoCommit = true,
  backchannels = false,
  overlapMs = ASIDE_OVERLAP_MS,
} = {}) {
  const open = new Map()
  const lastWordAt = new Map()
  const lastFinal = new Map()
  let aside = null
  let asideTimer = null

  const quietSince = (role, at) => at - (lastWordAt.get(role) ?? Number.NEGATIVE_INFINITY) >= settleMs
  const spokeAfter = (role, than) =>
    (lastWordAt.get(role) ?? Number.NEGATIVE_INFINITY) > (lastWordAt.get(than) ?? Number.NEGATIVE_INFINITY)

  const finish = (role, pending, finalText) => {
    const text = spokenText(finalText || pending?.text)
    if (text === '') return
    if (!pending && lastFinal.get(role) === text) return
    lastFinal.set(role, text)
    emit({ role, text, final: true })
  }

  const commit = (role, finalText, cascade = true) => {
    const pending = open.get(role)
    open.delete(role)
    // A completed reply closes the sentence it answered. Store the one that
    // started first, so a reload keeps the order the person saw.
    const caller = cascade && role === 'assistant' ? open.get('user') : undefined
    if (caller) open.delete('user')
    const callerFirst = Boolean(caller && (!pending || caller.at <= pending.at))
    if (callerFirst) finish('user', caller)
    finish(role, pending, finalText)
    if (caller && !callerFirst) finish('user', caller)
  }

  const write = (role, nextText, at = now()) => {
    if (autoCommit) {
      const them = otherRole(role)
      const ownEnds = open.has(role) && spokeAfter(them, role) && quietSince(role, at)
      // Both turns end at once when a reply was talked over. The one that
      // started first is stored first.
      if (ownEnds && open.has(them) && open.get(role).at < open.get(them).at) commit(role)
      if (open.has(them) && quietSince(them, at)) commit(them)
      if (ownEnds && open.has(role)) commit(role)
    }
    const pending = open.get(role)
    const text = nextText(pending?.text ?? '')
    lastWordAt.set(role, at)
    open.set(role, { text, at: pending?.at ?? at })
    const spoken = spokenText(text)
    if (spoken !== '') emit({ role, text: spoken, final: false })
  }

  const endAside = () => {
    clearTimeout(asideTimer)
    asideTimer = null
    const held = aside
    aside = null
    return held
  }

  /** The held sound was a reply after all: it joins the assistant's turn. */
  const keepAside = () => {
    const held = endAside()
    if (held) write('assistant', (previous) => `${previous}${held.text}`, held.at)
  }

  const callerTalking = (at) => open.has('user') && !quietSince('user', at) && at - lastWordAt.get('user') < overlapMs

  /** True when the piece was taken as a possible listening sound. */
  const heldAsAside = (role, piece) => {
    if (!backchannels) return false
    const at = now()
    if (role === 'user') {
      // The caller went on talking over a short sound: nobody answered them.
      if (aside && at - aside.at < overlapMs) endAside()
      else keepAside()
      return false
    }
    if (!aside && (open.has('assistant') || !callerTalking(at))) return false
    const held = endAside()
    const text = `${held?.text ?? ''}${piece}`
    if (!isListeningSound(text)) {
      write('assistant', (previous) => `${previous}${text}`)
      return true
    }
    aside = { text, at: held?.at ?? at }
    asideTimer = setTimeout(keepAside, overlapMs)
    asideTimer.unref?.()
    return true
  }

  return {
    /** Adds an incremental piece to the speaker's open turn. */
    append(role, piece) {
      if (!piece) return
      if (heldAsAside(role, piece)) return
      write(role, (previous) => `${previous}${piece}`)
    },
    /** Replaces the open turn with a cumulative transcript. */
    replace(role, text) {
      if (!text) return
      write(role, () => String(text))
    },
    /** Ends the speaker's turn; a provider's final text wins over the pieces. */
    commit,
    commitAll() {
      if (aside && now() - aside.at >= overlapMs) keepAside()
      else endAside()
      const reply = open.get('assistant')
      const caller = open.get('user')
      if (reply && caller && reply.at < caller.at) commit('assistant')
      commit('user')
      commit('assistant')
    },
    /** The open turn, or the last finished one, for the speaker. */
    text(role) {
      const pending = open.get(role)
      return pending ? spokenText(pending.text) : (lastFinal.get(role) ?? '')
    },
  }
}
