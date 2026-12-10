import { z } from 'zod'
import {
  GetChatRunActiveResponseSchema,
  GetChatRunEventsResponseSchema,
  GetChatRunListResponseSchema,
  GetChatRunShowResponseSchema,
  GetChatRunStepsResponseSchema,
  PostChatRunAnswerResponseSchema,
  PostChatRunContinueResponseSchema,
  PostChatRunStopResponseSchema,
} from '@/generated/api-schemas'
import { httpClient } from './httpClient'

export type ChatRunView = z.infer<typeof GetChatRunShowResponseSchema>
export type ChatRunEventsView = z.infer<typeof GetChatRunEventsResponseSchema>
export type ChatRunStepsView = z.infer<typeof GetChatRunStepsResponseSchema>
export type ChatRunMarks = z.infer<typeof GetChatRunActiveResponseSchema>

const path = (id: string): string => `/api/v1/runs/${encodeURIComponent(id)}`

/** The runs the signed-in person started in one chat, newest first. */
export async function fetchChatRuns(chatId: number): Promise<ChatRunView[]> {
  const data = await httpClient('/api/v1/runs', {
    params: { chatId: String(chatId) },
    schema: GetChatRunListResponseSchema,
  })
  return data.runs
}

export async function fetchChatRun(id: string): Promise<ChatRunView> {
  return httpClient(path(id), { schema: GetChatRunShowResponseSchema })
}

/** The run's events after a cursor; 0 reads them from the start. */
export async function fetchChatRunEvents(id: string, after: number): Promise<ChatRunEventsView> {
  return httpClient(`${path(id)}/events`, {
    params: { after: String(after) },
    schema: GetChatRunEventsResponseSchema,
  })
}

/** The steps a run kept: what it thought, said and called. They outlive the event log. */
export async function fetchChatRunSteps(id: string): Promise<ChatRunStepsView> {
  return httpClient(`${path(id)}/steps`, { schema: GetChatRunStepsResponseSchema })
}

/** Asks a run to stop. What it wrote stays. */
export async function stopChatRun(
  id: string
): Promise<z.infer<typeof PostChatRunStopResponseSchema>> {
  return httpClient(`${path(id)}/stop`, { method: 'POST', schema: PostChatRunStopResponseSchema })
}

/**
 * "Keep going": starts a run that goes on where an ended one stopped, in the
 * same answer. Answers 409 when that run cannot go on any more.
 */
export async function continueChatRun(id: string): Promise<ChatRunView> {
  return httpClient('/api/v1/runs', {
    method: 'POST',
    body: JSON.stringify({ continueFrom: id }),
    schema: PostChatRunContinueResponseSchema,
  })
}

/** One answer to a question of a run: an option, several where it takes several, a typed text, or left to the run. */
export interface ChatRunAnswer {
  id: string
  option: number | null
  /** The ticked options of a question that takes several. */
  options?: number[]
  text: string | null
  skipped: boolean
}

/** Answers what a waiting run asked. Answers 409 when it asks nothing any more. */
export async function answerChatRun(id: string, answers: ChatRunAnswer[]): Promise<ChatRunView> {
  return httpClient(`${path(id)}/answer`, {
    method: 'POST',
    body: JSON.stringify({ answers }),
    schema: PostChatRunAnswerResponseSchema,
  })
}

/** The chats in which a run of the signed-in person works or waits for them. */
export async function fetchChatRunMarks(): Promise<ChatRunMarks> {
  return httpClient('/api/v1/runs/active', { schema: GetChatRunActiveResponseSchema })
}
