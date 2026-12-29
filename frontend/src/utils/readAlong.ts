import type { Message } from '@/stores/history'
import type { FollowedAnswer, LaterVersion } from '@/stores/sharedChat'
import { IN_PROGRESS_TURN_ID } from '@/utils/inProgressTurn'
import { personOf } from '@/utils/messagePeople'

function hasWords(answer: FollowedAnswer): boolean {
  return answer.parts.some((part) => Boolean(part.content?.trim()))
}

/**
 * The messages with the answer somebody else is getting. Its words go into
 * the row it already has, or into a bubble of their own at the end, where the
 * finished answer will stand. The answer is no message of the transcript: the
 * page counts one as its own running turn, and its composer would offer Stop.
 */
export function withAnswerInTheMaking(
  messages: Message[],
  answer: FollowedAnswer | null
): Message[] {
  if (answer === null) return messages
  const live = { parts: answer.parts, isStreaming: !answer.paused }
  if (answer.messageId !== null) {
    return messages.map((message) =>
      message.backendMessageId === answer.messageId
        ? {
            ...message,
            ...live,
            people: message.people && { ...message.people, asksPerson: answer.paused },
          }
        : message
    )
  }
  const question = messages.find((message) => message.backendMessageId === answer.questionId)
  const cards = messages.find((message) => message.id === IN_PROGRESS_TURN_ID)
  const cardsOfThis = cards?.people !== undefined && personOf(cards.people) === answer.replyTo
  // Until there is a word, the cards of its steps say more than an empty bubble.
  if (cardsOfThis && !hasWords(answer)) return messages
  return [
    ...messages.filter((message) => !(cardsOfThis && message.id === IN_PROGRESS_TURN_ID)),
    {
      id: `read-along-${answer.turn}`,
      role: 'assistant',
      timestamp: answer.startedAt,
      ...live,
      people: {
        authorId: null,
        replyTo: answer.replyTo,
        trackId: question?.people?.trackId ?? null,
        waiting: false,
        unanswered: false,
        stopped: false,
        asksPerson: answer.paused,
      },
    },
  ]
}

/**
 * The messages without the second copy of an own question that is being asked
 * again: until the new answer is recorded as a version, the server lists the
 * question twice. One that waits stays, so its person can take it back.
 */
export function withoutRepeatedQuestions(
  messages: Message[],
  versions: ReadonlyMap<number, LaterVersion>,
  readerId: number | null
): Message[] {
  if (versions.size === 0) return messages
  return messages.filter((message) => {
    const people = message.people
    return !(
      message.role === 'user' &&
      people?.authorId === readerId &&
      people?.trackId != null &&
      versions.has(people.trackId) &&
      !people.waiting &&
      !people.unanswered &&
      !people.stopped
    )
  })
}
