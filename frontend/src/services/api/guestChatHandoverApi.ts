import { ClaimGuestChatResponseSchema } from '@/generated/api-schemas'
import { httpClient } from './httpClient'

/** Moves the chat of a guest session into the signed-in account. */
export const claimGuestChat = (sessionId: string) =>
  httpClient('/api/v1/chats/guest-claim', {
    method: 'POST',
    body: JSON.stringify({ sessionId }),
    schema: ClaimGuestChatResponseSchema,
  })
