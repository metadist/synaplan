/**
 * Who wrote a message and whom an answer is for, in a chat several people
 * write in. A message of any other chat carries none of this and belongs to
 * the person who reads it.
 */
export interface MessagePeople {
  /** The person who wrote this message; null on an answer. */
  authorId: number | null
  /** The person this answer is for; null on a message of a person. */
  replyTo: number | null
  /** The turn of that person: a message and its answer have the same number. */
  trackId: number | null
  /** The answer has not started: another answer in the chat comes first. */
  waiting: boolean
  /** No answer comes: its person may no longer write here, or it broke off. */
  unanswered: boolean
  /** Its person took the message back, or stopped its answer. */
  stopped: boolean
  /** Its person wrote to the others in the chat, not to the AI: no answer comes, and none is missing. */
  amongPeople?: boolean
  /** Nobody called the AI, so most likely no answer comes: it shows once the server starts one. */
  unasked?: boolean
  /** The answer asked its person something: nobody else can go on with it. */
  asksPerson?: boolean
}

/** Set only in a chat several people write in. */
export interface PeopledMessage {
  people?: MessagePeople
}

/** The people of a message as a stored row names them. */
export interface ApiMessagePeople {
  authorId?: number | null
  replyTo?: number | null
  trackId?: number | null
  waiting?: boolean | null
  unanswered?: boolean | null
  stopped?: boolean | null
  amongPeople?: boolean | null
}

/** A row outside such a chat has neither an author nor a person it answers. */
export function peopleFields(row: ApiMessagePeople): PeopledMessage {
  const authorId = row.authorId ?? null
  const replyTo = row.replyTo ?? null
  if (authorId === null && replyTo === null) return {}
  return {
    people: {
      authorId,
      replyTo,
      trackId: row.trackId || null,
      waiting: row.waiting === true,
      unanswered: row.unanswered === true,
      stopped: row.stopped === true,
      ...(row.amongPeople ? { amongPeople: true } : {}),
    },
  }
}

/** The person whose turn a message belongs to: who asked, on the question and on its answer. */
export function personOf(people: MessagePeople): number | null {
  return people.authorId ?? people.replyTo
}

/**
 * Whether this message is part of the reader's own turn. Only that person can
 * edit, repeat, continue or stop it; the server refuses everybody else.
 */
export function isOwnTurn(message: PeopledMessage, readerId: number | null): boolean {
  return message.people === undefined || personOf(message.people) === readerId
}

/** The people of a turn the reader has just started, before the server has stored it. */
export function ownPeople(
  role: 'user' | 'assistant',
  readerId: number,
  trackId: number
): MessagePeople {
  return {
    authorId: role === 'user' ? readerId : null,
    replyTo: role === 'user' ? null : readerId,
    trackId,
    waiting: false,
    unanswered: false,
    stopped: false,
  }
}

/**
 * The question an answer replies to: the message right before it. In a chat
 * several people write in others may have written in between, so there it is
 * the last message of the person the answer is for, of the same turn if known.
 */
export function questionBefore<T extends PeopledMessage & { role: string }>(
  messages: readonly T[],
  index: number
): T | null {
  const answered = messages[index]?.people
  const questions = messages.slice(0, Math.max(0, index)).filter((row) => row.role === 'user')
  if (!answered) return questions.at(-1) ?? null
  const person = personOf(answered)
  const own = questions.filter((row) => row.people && personOf(row.people) === person)
  const sameTurn = own.filter((row) => row.people?.trackId === answered.trackId)
  return (answered.trackId !== null ? sameTurn.at(-1) : undefined) ?? own.at(-1) ?? null
}

/** Whether the question `message` has an answer in the chat, also one that was cut short. */
export function hasAnswer<T extends PeopledMessage & { role: string }>(
  messages: readonly T[],
  message: T
): boolean {
  const asked = message.people
  if (!asked || asked.trackId === null) return false
  return messages.some(
    (row) =>
      row.role === 'assistant' &&
      row.people?.trackId === asked.trackId &&
      row.people.replyTo === asked.authorId
  )
}

/** The question the reader's turn `trackId` was started with. */
export function questionOfTurn<T extends PeopledMessage & { role: string }>(
  messages: readonly T[],
  trackId: number | undefined
): T | undefined {
  return messages
    .filter((row) => row.role === 'user' && (!row.people || row.people.trackId === trackId))
    .at(-1)
}
