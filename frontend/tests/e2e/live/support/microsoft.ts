/**
 * The suite's own access to the Microsoft mailbox the `connect` account
 * connected, over Microsoft Graph with fetch. It plants the mail the
 * installation is asked about, finds the appointment the installation
 * entered, and deletes both. It never goes through the installation: the
 * point is to see the result in the target system.
 *
 * The access is a small app registration of its own (a public client without
 * a secret; delegated Mail.ReadWrite, Calendars.ReadWrite, User.Read and
 * offline_access) and a refresh token of the mailbox, taken once with a
 * device code. Microsoft hands out a new refresh token with every access
 * token. The suite writes it back to its file before it uses the access, so
 * the access lives on as long as it is used; an old token keeps working until
 * it runs out on its own (90 days). No token is ever part of an error message.
 */
import fs from 'fs'
import type { AppApi } from './app'
import type { LiveEnv, MicrosoftTarget } from './env'
import { LiveStop, must } from './results'

export interface CalendarEntry {
  id: string
  subject: string
  /** Null when Graph gave no start the suite can read; such an entry is still deleted. */
  start: Date | null
}

export interface PlantedMail {
  id: string
  /** The same in every answer of Graph, whatever id form the answer uses. */
  internetMessageId: string
  isDraft: boolean
  fromName: string
  receivedAt: Date | null
}

const GRAPH_URL = 'https://graph.microsoft.com/v1.0'
const SCOPES = 'offline_access User.Read Mail.ReadWrite Calendars.ReadWrite'
/** Microsoft that accepts the connection but says nothing counts as down. */
const ANSWER_WITHIN_MS = 15_000
/** A test mailbox nobody else works in never needs more pages than this. */
const MAX_PAGES = 10
/** Ids that stay the same when an item moves to another folder. */
const PREFER = 'IdType="ImmutableId", outlook.timezone="UTC"'
/** The category that marks a mail the suite planted. */
export const MAIL_MARK = 'qa-live'

/** The suite's access, or the end of the check as not configured. */
export function configured(live: LiveEnv): MicrosoftTarget {
  if (!live.microsoft) {
    throw new LiveStop('skipped', 'not_configured', 'no Microsoft mailbox access is configured')
  }
  return live.microsoft
}

function tokenUrl(target: MicrosoftTarget): string {
  return `https://login.microsoftonline.com/${target.tenant}/oauth2/v2.0/token`
}

/** Microsoft's own error word, e.g. `invalid_grant` or `ErrorItemNotFound`; never a token. */
async function errorWord(response: Response): Promise<string> {
  try {
    const body = (await response.json()) as { error?: unknown }
    const error = body.error
    if (typeof error === 'string') return ` (${error})`
    if (error && typeof error === 'object' && 'code' in error && typeof error.code === 'string') {
      return ` (${error.code})`
    }
    return ''
  } catch {
    return ''
  }
}

function storedRefreshToken(target: MicrosoftTarget): string {
  let stored: string
  try {
    stored = fs.readFileSync(target.tokenFile, 'utf8').trim()
  } catch {
    throw new LiveStop('skipped', 'access_expired', 'the Microsoft token file cannot be read')
  }
  if (stored === '' || /\s/.test(stored)) {
    throw new LiveStop('skipped', 'access_expired', 'the Microsoft token file holds no token')
  }
  return stored
}

/**
 * Replace the file in one rename, so no run ever reads half a token. The new
 * file is written next to it: its folder must be writable by the suite.
 */
function keepRefreshToken(target: MicrosoftTarget, token: string): void {
  const temporary = `${target.tokenFile}.partial`
  try {
    fs.writeFileSync(temporary, `${token}\n`, { mode: 0o600 })
    fs.renameSync(temporary, target.tokenFile)
  } catch {
    fs.rmSync(temporary, { force: true })
    // The old token still works, but runs out unless the new one is kept.
    throw new LiveStop(
      'blocked',
      'prerequisite_failed',
      'the renewed Microsoft refresh token cannot be written to its file'
    )
  }
}

/**
 * A fresh access token, and the renewed refresh token written back. Microsoft
 * down blocks the check as `target_down`; a refresh token Microsoft no longer
 * takes, or an app registration it refuses, skips it as `access_expired`:
 * a person has to take a new one on the runner's box, and the installation
 * did nothing wrong.
 */
export async function accessToken(target: MicrosoftTarget): Promise<string> {
  let response: Response
  try {
    response = await fetch(tokenUrl(target), {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({
        grant_type: 'refresh_token',
        refresh_token: storedRefreshToken(target),
        client_id: target.clientId,
        scope: SCOPES,
      }).toString(),
      redirect: 'manual',
      signal: AbortSignal.timeout(ANSWER_WITHIN_MS),
    })
  } catch (error) {
    if (error instanceof LiveStop) throw error
    throw new LiveStop('blocked', 'target_down', 'Microsoft sign-in does not answer')
  }
  if (response.status === 400 || response.status === 401) {
    throw new LiveStop(
      'skipped',
      'access_expired',
      `Microsoft refuses the refresh token of the suite${await errorWord(response)}`
    )
  }
  if (!response.ok) {
    throw new LiveStop('blocked', 'target_down', `Microsoft sign-in answered ${response.status}`)
  }
  const body = (await response.json()) as { access_token?: unknown; refresh_token?: unknown }
  if (typeof body.access_token !== 'string' || body.access_token === '') {
    throw new LiveStop('blocked', 'target_down', 'the Microsoft token answer holds no token')
  }
  if (typeof body.refresh_token === 'string' && body.refresh_token !== '') {
    keepRefreshToken(target, body.refresh_token)
  }
  return body.access_token
}

/**
 * One Graph call. Whatever keeps the suite from seeing into the mailbox is no
 * failure of the installation: Microsoft down, busy or slow blocks the check
 * as `target_down`; the suite's own access refused (revoked, a permission
 * missing) skips it as `access_expired`.
 */
async function call(
  token: string,
  method: 'GET' | 'POST' | 'DELETE',
  route: string,
  body?: object
): Promise<Response> {
  const url = route.startsWith(`${GRAPH_URL}/`) ? route : `${GRAPH_URL}${route}`
  // Ids are long and say nothing in a result file.
  const path = new URL(url).pathname
    .split('/')
    .map((segment) => (segment.length > 30 ? '…' : segment))
    .join('/')
  const what = `${method} ${path}`
  let response: Response
  try {
    response = await fetch(url, {
      method,
      headers: {
        Authorization: `Bearer ${token}`,
        Prefer: PREFER,
        ...(body ? { 'Content-Type': 'application/json' } : {}),
      },
      body: body ? JSON.stringify(body) : undefined,
      redirect: 'manual',
      signal: AbortSignal.timeout(ANSWER_WITHIN_MS),
    })
  } catch {
    throw new LiveStop('blocked', 'target_down', `Microsoft Graph does not answer ${what}`)
  }
  if (response.status === 401 || response.status === 403) {
    throw new LiveStop(
      'skipped',
      'access_expired',
      `Microsoft Graph refuses the suite's own access on ${what}${await errorWord(response)}`
    )
  }
  if (response.status === 429 || response.status >= 500) {
    throw new LiveStop(
      'blocked',
      'target_down',
      `Microsoft Graph answered ${response.status} on ${what}`
    )
  }
  return response
}

async function json<T>(token: string, route: string): Promise<T> {
  const response = await call(token, 'GET', route)
  if (!response.ok) {
    throw new Error(`Microsoft Graph answered ${response.status}${await errorWord(response)}`)
  }
  return (await response.json()) as T
}

/** Every page of a Graph list, following its next links on Graph only. */
async function all<T>(token: string, route: string): Promise<T[]> {
  const found: T[] = []
  let next: string | undefined = route
  for (let pages = 0; next; pages++) {
    if (pages >= MAX_PAGES) throw new Error(`the mailbox lists more than ${MAX_PAGES} pages`)
    const page: { value?: T[]; '@odata.nextLink'?: string } = await json(token, next)
    found.push(...(page.value ?? []))
    next = page['@odata.nextLink']
    if (next && !next.startsWith(`${GRAPH_URL}/`)) throw new Error('a next link leaves Graph')
  }
  return found
}

/**
 * The account's Microsoft connections test `connected`. A connection that
 * needs a person, or none at all, blocks the check: the installation would
 * rightly leave it out.
 */
export async function testConnections(app: AppApi): Promise<void> {
  const connections = (await app.connections()).filter((connection) => connection.type === 'm365')
  if (connections.length === 0) {
    throw new LiveStop('blocked', 'reauth_required', 'the account has no Microsoft connection')
  }
  for (const connection of connections) {
    const tested = await app.testConnection(connection.id)
    if (tested.status === 'reauth_required') {
      throw new LiveStop('blocked', 'reauth_required', 'a person has to connect Microsoft again')
    }
    must(tested.status === 'connected', 'wrong_content', `the connection is ${tested.status}`)
  }
}

/** The suite can read the inbox and the calendar, or no check could judge anything. */
export async function reachMailbox(token: string): Promise<void> {
  await json(token, '/me/mailFolders/inbox?$select=id')
  await json(token, '/me/calendar?$select=id')
}

/** The appointments between two instants, recurring ones as single entries. */
export async function appointments(token: string, from: Date, to: Date): Promise<CalendarEntry[]> {
  const query = new URLSearchParams({
    startDateTime: from.toISOString(),
    endDateTime: to.toISOString(),
    $select: 'id,subject,start',
    $top: '100',
  })
  const rows = await all<{
    id?: string
    subject?: string
    start?: { dateTime?: string; timeZone?: string }
  }>(token, `/me/calendarView?${query.toString()}`)
  return rows.flatMap((row) => {
    if (!row.id) return []
    const start = row.start
    // Asked for in UTC (PREFER), so the wall time is UTC.
    const at =
      start?.dateTime && start.timeZone === 'UTC'
        ? new Date(`${start.dateTime.slice(0, 19)}Z`)
        : null
    return [
      {
        id: row.id,
        subject: row.subject ?? '',
        start: at && !Number.isNaN(at.getTime()) ? at : null,
      },
    ]
  })
}

/** Delete an appointment; one that is already gone is fine. */
export async function removeAppointment(token: string, id: string): Promise<void> {
  const response = await call(token, 'DELETE', `/me/events/${encodeURIComponent(id)}`)
  if (response.ok || response.status === 404) return
  throw new Error(`Microsoft Graph delete answered ${response.status}${await errorWord(response)}`)
}

/**
 * Put a mail into the inbox as if it had arrived at `receivedAt`: no draft,
 * read, from the given sender, marked with the suite's category. Graph has no
 * import of received mail; these three MAPI properties are its known way
 * (message flags "read", submit time, delivery time). Whether Microsoft kept
 * all of it, `plantedMail()` says.
 */
export async function plantMail(
  token: string,
  mail: {
    fromName: string
    fromAddress: string
    subject: string
    text: string
    receivedAt: Date
  }
): Promise<string> {
  const sender = { emailAddress: { name: mail.fromName, address: mail.fromAddress } }
  const at = mail.receivedAt.toISOString()
  const response = await call(token, 'POST', '/me/mailFolders/inbox/messages', {
    subject: mail.subject,
    body: { contentType: 'text', content: mail.text },
    from: sender,
    sender,
    categories: [MAIL_MARK],
    singleValueExtendedProperties: [
      { id: 'Integer 0x0E07', value: '1' },
      { id: 'SystemTime 0x0039', value: at },
      { id: 'SystemTime 0x0E06', value: at },
    ],
  })
  if (!response.ok) {
    throw new LiveStop(
      'blocked',
      'prerequisite_failed',
      `Microsoft does not take the planted mail: ${response.status}${await errorWord(response)}`
    )
  }
  const id = ((await response.json()) as { id?: unknown }).id
  if (typeof id !== 'string' || id === '') throw new Error('the planted mail has no id')
  return id
}

/** The planted mail as Microsoft keeps it. */
export async function plantedMail(token: string, id: string): Promise<PlantedMail> {
  const row = await json<{
    internetMessageId?: string
    isDraft?: boolean
    from?: { emailAddress?: { name?: string } }
    receivedDateTime?: string
  }>(
    token,
    `/me/messages/${encodeURIComponent(id)}?$select=internetMessageId,isDraft,from,receivedDateTime`
  )
  const received = row.receivedDateTime ? new Date(row.receivedDateTime) : null
  return {
    id,
    internetMessageId: row.internetMessageId ?? '',
    isDraft: row.isDraft !== false,
    fromName: row.from?.emailAddress?.name ?? '',
    receivedAt: received && !Number.isNaN(received.getTime()) ? received : null,
  }
}

/**
 * The internet message ids of the mails Microsoft's search finds when it is
 * asked as the installation asks it for a person's question about their mail
 * (`GraphClient::searchMessages`): one `$search` with the sender and the
 * first day, one page of 20. The installation adds the words of the question
 * the model picks; without them this search is a little looser, so a slow
 * index can still show as a wrong answer, never as a pass. The search answers
 * with the mailbox's own ids even when the request asks for immutable ones,
 * so its ids never equal the planted mail's id; the internet message id is
 * the same in both answers.
 */
export async function searchMail(
  token: string,
  ask: { from: string; since: string }
): Promise<string[]> {
  const sender = ask.from.replace(/"/g, '')
  const from = /\s/.test(sender) ? `\\"${sender}\\"` : sender
  const query = new URLSearchParams({
    $search: `"from:${from} received>=${ask.since}"`,
    $top: '20',
    $select: 'internetMessageId',
  })
  const page = await json<{ value?: { internetMessageId?: string }[] }>(
    token,
    `/me/messages?${query.toString()}`
  )
  return (page.value ?? []).flatMap((row) => (row.internetMessageId ? [row.internetMessageId] : []))
}

/** Every mail of the suite: in any folder, the deleted items included. */
export async function markedMails(token: string): Promise<string[]> {
  const query = new URLSearchParams({
    $filter: `categories/any(c:c eq '${MAIL_MARK}')`,
    $select: 'id',
    $top: '50',
  })
  const rows = await all<{ id?: string }>(token, `/me/messages?${query.toString()}`)
  return rows.flatMap((row) => (row.id ? [row.id] : []))
}

/**
 * Delete a mail for good. A mail in the deleted items is still found by the
 * mailbox search and would answer the next run's question; one that is
 * already gone is fine.
 */
export async function removeMail(token: string, id: string): Promise<void> {
  const response = await call(
    token,
    'POST',
    `/me/messages/${encodeURIComponent(id)}/permanentDelete`
  )
  if (response.ok || response.status === 404) return
  throw new Error(`Microsoft Graph delete answered ${response.status}${await errorWord(response)}`)
}
