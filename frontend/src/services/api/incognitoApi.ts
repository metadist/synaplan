import { z } from 'zod'
import {
  GetIncognitoRunEventsResponseSchema,
  GetIncognitoRunShowResponseSchema,
  PostIncognitoRunAnswerResponseSchema,
  PostIncognitoRunContinueResponseSchema,
  PostIncognitoRunStopResponseSchema,
  PostIncognitoSessionTouchResponseSchema,
} from '@/generated/api-schemas'
import type { ChatRunAnswer } from './chatRunApi'
import { getApiBaseUrl, httpClient } from './httpClient'

/**
 * The incognito session of this tab and its runs. The session is named by a
 * secret only this tab holds; the server keeps its hash in Redis and nothing
 * in the database. Everyone else, and any other tab, gets 404.
 */
export const INCOGNITO_HEADER = 'X-Incognito-Session'

export type IncognitoRunView = z.infer<typeof GetIncognitoRunShowResponseSchema>
export type IncognitoRunEvents = z.infer<typeof GetIncognitoRunEventsResponseSchema>

const headers = (secret: string): Record<string, string> => ({ [INCOGNITO_HEADER]: secret })
const path = (id: string): string => `/api/v1/incognito/runs/${encodeURIComponent(id)}`

/**
 * A sign of life: the session, its runs and its files live on for 30 more
 * minutes, and the files the tab names join it. A tab that comes back
 * (resume) gets 404 once its session has ended, instead of a new one.
 */
export async function touchIncognitoSession(secret: string, files: number[]): Promise<void> {
  await httpClient('/api/v1/incognito/session', {
    method: 'POST',
    headers: headers(secret),
    body: JSON.stringify({ files, resume: false }),
  })
}

/** The sign of life of a tab that came back: the runs its session holds, or 404 once it ended. */
export async function resumeIncognitoSession(secret: string, files: number[]): Promise<string[]> {
  const resumed = await httpClient('/api/v1/incognito/session', {
    method: 'POST',
    headers: headers(secret),
    body: JSON.stringify({ files, resume: true }),
    schema: PostIncognitoSessionTouchResponseSchema,
  })
  return resumed.runs
}

/** Leaving deletes the session with its runs and files at once. */
export async function leaveIncognitoSession(secret: string): Promise<void> {
  await httpClient('/api/v1/incognito/session/leave', {
    method: 'POST',
    headers: headers(secret),
    body: JSON.stringify({ now: true }),
  })
}

/**
 * A closing tab: the server deletes the session after a short wait, unless
 * this tab comes back (a reload). A page that unloads cannot set headers on
 * a beacon, so the secret goes in a plain-text body. The files the tab made
 * since its last sign of life join the session first, so they go with it.
 */
export function leaveIncognitoSessionLater(secret: string, files: number[]): void {
  const url = `${getApiBaseUrl()}/api/v1/incognito/session/leave`
  const body = JSON.stringify({ session: secret, now: false, files })
  const blob = new Blob([body], { type: 'text/plain' })
  if (typeof navigator.sendBeacon === 'function' && navigator.sendBeacon(url, blob)) return
  void fetch(url, { method: 'POST', body: blob, credentials: 'include', keepalive: true }).catch(
    () => {
      // The tab is gone: the session ends on its own 30 minutes after its last sign of life.
    }
  )
}

export async function fetchIncognitoRun(secret: string, id: string): Promise<IncognitoRunView> {
  return httpClient(path(id), {
    headers: headers(secret),
    schema: GetIncognitoRunShowResponseSchema,
  })
}

export async function fetchIncognitoRunEvents(
  secret: string,
  id: string,
  after: number
): Promise<IncognitoRunEvents> {
  return httpClient(`${path(id)}/events`, {
    headers: headers(secret),
    params: { after: String(after) },
    schema: GetIncognitoRunEventsResponseSchema,
  })
}

export async function stopIncognitoRun(
  secret: string,
  id: string
): Promise<z.infer<typeof PostIncognitoRunStopResponseSchema>> {
  return httpClient(`${path(id)}/stop`, {
    method: 'POST',
    headers: headers(secret),
    schema: PostIncognitoRunStopResponseSchema,
  })
}

export async function answerIncognitoRun(
  secret: string,
  id: string,
  answers: ChatRunAnswer[]
): Promise<IncognitoRunView> {
  return httpClient(`${path(id)}/answer`, {
    method: 'POST',
    headers: headers(secret),
    body: JSON.stringify({ answers }),
    schema: PostIncognitoRunAnswerResponseSchema,
  })
}

/** "Keep going" for the session's latest run. Answers 409 when it cannot go on. */
export async function continueIncognitoRun(secret: string, id: string): Promise<IncognitoRunView> {
  return httpClient(`${path(id)}/continue`, {
    method: 'POST',
    headers: headers(secret),
    schema: PostIncognitoRunContinueResponseSchema,
  })
}
