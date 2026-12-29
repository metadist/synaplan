import type { Message } from '@/stores/history'
import type { FollowedAnswer } from '@/stores/sharedChat'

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
  return [
    ...messages,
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
  askedAgain: ReadonlySet<number>,
  readerId: number | null
): Message[] {
  if (askedAgain.size === 0) return messages
  return messages.filter((message) => {
    const people = message.people
    return !(
      message.role === 'user' &&
      people?.authorId === readerId &&
      people?.trackId != null &&
      askedAgain.has(people.trackId) &&
      !people.waiting &&
      !people.unanswered &&
      !people.stopped
    )
  })
}
