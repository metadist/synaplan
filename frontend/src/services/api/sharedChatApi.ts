import type { z } from 'zod'
import { GetChatMembersResponseSchema, GetLiveChatResponseSchema } from '@/generated/api-schemas'
import { httpClient } from './httpClient'

export type ChatMember = z.infer<typeof GetChatMembersResponseSchema>['members'][number]
export type LiveChatState = z.infer<typeof GetLiveChatResponseSchema>
export type AnswerInTheMaking = NonNullable<LiveChatState['answer']>

/** The people of a chat several people write in. */
export async function fetchChatMembers(chatId: number): Promise<ChatMember[]> {
  const data = await httpClient(`/api/v1/chats/${chatId}/members`, {
    schema: GetChatMembersResponseSchema,
  })
  return data.members
}

/**
 * What is new in the chat. With the `turn` and `seq` of an answer the page
 * already follows, only the words after them come back.
 */
export async function fetchLiveChat(
  chatId: number,
  following: { turn: string; seq: number } | null
): Promise<LiveChatState> {
  return httpClient(`/api/v1/chats/${chatId}/live`, {
    params: following ? { turn: following.turn, after: String(following.seq) } : {},
    schema: GetLiveChatResponseSchema,
  })
}
