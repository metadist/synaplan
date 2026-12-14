/**
 * The runs of a guest's chat. Every guest's run belongs to the one account
 * all guests share, so the guest's session, sent in a header and never in
 * the address, is what reaches them. Anything that is not this guest's run
 * answers 404, never 401: a guest is never sent to the sign-in page.
 */
import { z } from 'zod'
import {
  GetGuestRunEventsResponseSchema,
  GetGuestRunListResponseSchema,
  GetGuestRunShowResponseSchema,
  GetGuestRunStepsResponseSchema,
  PostGuestRunAnswerResponseSchema,
  PostGuestRunContinueResponseSchema,
  PostGuestRunStopResponseSchema,
} from '@/generated/api-schemas'
import type { ChatRunAnswer, ChatRunEventsView, ChatRunStepsView, ChatRunView } from './chatRunApi'
import { httpClient } from './httpClient'

export const GUEST_SESSION_HEADER = 'X-Guest-Session'

const headers = (session: string): Record<string, string> => ({ [GUEST_SESSION_HEADER]: session })
const path = (id: string): string => `/api/v1/guest/runs/${encodeURIComponent(id)}`

/** The runs of the guest's chat, newest first. */
export async function fetchGuestRuns(session: string): Promise<ChatRunView[]> {
  const data = await httpClient('/api/v1/guest/runs', {
    headers: headers(session),
    schema: GetGuestRunListResponseSchema,
  })
  return data.runs
}

export async function fetchGuestRun(session: string, id: string): Promise<ChatRunView> {
  return httpClient(path(id), { headers: headers(session), schema: GetGuestRunShowResponseSchema })
}

export async function fetchGuestRunEvents(
  session: string,
  id: string,
  after: number
): Promise<ChatRunEventsView> {
  return httpClient(`${path(id)}/events`, {
    headers: headers(session),
    params: { after: String(after) },
    schema: GetGuestRunEventsResponseSchema,
  })
}

export async function fetchGuestRunSteps(session: string, id: string): Promise<ChatRunStepsView> {
  return httpClient(`${path(id)}/steps`, {
    headers: headers(session),
    schema: GetGuestRunStepsResponseSchema,
  })
}

export async function stopGuestRun(
  session: string,
  id: string
): Promise<z.infer<typeof PostGuestRunStopResponseSchema>> {
  return httpClient(`${path(id)}/stop`, {
    method: 'POST',
    headers: headers(session),
    schema: PostGuestRunStopResponseSchema,
  })
}

export async function answerGuestRun(
  session: string,
  id: string,
  answers: ChatRunAnswer[]
): Promise<ChatRunView> {
  return httpClient(`${path(id)}/answer`, {
    method: 'POST',
    headers: headers(session),
    body: JSON.stringify({ answers }),
    schema: PostGuestRunAnswerResponseSchema,
  })
}

/**
 * "Keep going" costs the guest one free message. Answers 409 when the run
 * cannot go on and 429 when the free messages are used up.
 */
export async function continueGuestRun(session: string, id: string): Promise<ChatRunView> {
  return httpClient(`${path(id)}/continue`, {
    method: 'POST',
    headers: headers(session),
    schema: PostGuestRunContinueResponseSchema,
  })
}
