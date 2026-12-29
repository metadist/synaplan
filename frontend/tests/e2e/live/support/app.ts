/**
 * The installation's API as the live suite uses it: a session per account
 * behind the start lock, the cost counter, and deleting what the suite made.
 *
 * Nothing here signs out, calls an admin route or changes a setting of the
 * account or the installation.
 */
import fs from 'fs'
import path from 'path'
import { request as playwrightRequest, type APIRequestContext, type Page } from '@playwright/test'
import { OWN_PREFIX, type AccountKey, type LiveEnv } from './env'
import { LiveStop, classifyError } from './results'

/** The access cookie lives 300 s; renew well before that. */
const REFRESH_AFTER_MS = 200_000
/** A finished answer is in the message list within this time. */
const STORED_WITHIN_MS = 10_000
/** Leftovers of a crashed run are deleted once they are this old. */
export const STALE_AFTER_MS = 60 * 60 * 1000

/**
 * Ask again every two seconds until something is there or the time is over.
 * For results that arrive after the answer ended: a memory a worker writes,
 * a file or an appointment delivered to a cloud.
 */
export async function eventually<T>(read: () => Promise<T[]>, withinMs: number): Promise<T[]> {
  const deadline = Date.now() + withinMs
  for (;;) {
    const found = await read()
    if (found.length > 0 || Date.now() > deadline) return found
    await new Promise((resolve) => setTimeout(resolve, 2_000))
  }
}

/** Run every removal, whatever the one before did. Returns what failed. */
export async function removeAll(removals: [string, () => Promise<void>][]): Promise<string[]> {
  const failures: string[] = []
  for (const [what, remove] of removals) {
    try {
      await remove()
    } catch (error) {
      failures.push(`${what}: ${error instanceof Error ? error.message : String(error)}`)
    }
  }
  return failures
}

export interface LiveSession {
  key: AccountKey
  /** The account the session belongs to, lower case. */
  email: string
  storagePath: string
  /** The request context with a valid access cookie. */
  api(): Promise<APIRequestContext>
  dispose(): Promise<void>
}

interface RuntimeConfig {
  build?: { version?: string }
  turnstile?: { enabled?: boolean }
  recaptcha?: { enabled?: boolean }
  auth?: { guestChatEnabled?: boolean }
}

/**
 * The first half of the start lock, before any request: both addresses are on
 * the host list, the account list is not empty, and nothing the suite writes
 * would land in a repository.
 */
export function refuseStart(env: LiveEnv): void {
  if (env.startProblems.length > 0) {
    throw new LiveStop('blocked', 'start_refused', env.startProblems.join('; '))
  }
}

export async function runtimeConfig(env: LiveEnv): Promise<RuntimeConfig> {
  refuseStart(env)
  const response = await fetch(`${env.apiUrl}/api/v1/config/runtime`)
  if (!response.ok) {
    throw new LiveStop('fail', 'no_answer', `runtime config answered ${response.status}`)
  }
  return (await response.json()) as RuntimeConfig
}

export function hasCaptcha(config: RuntimeConfig): boolean {
  return config.turnstile?.enabled === true || config.recaptcha?.enabled === true
}

function writePrivate(file: string, content: string): void {
  fs.mkdirSync(path.dirname(file), { recursive: true })
  const partial = `${file}.partial`
  fs.writeFileSync(partial, content, { mode: 0o600 })
  fs.renameSync(partial, file)
}

/**
 * What a sign-in route's refusal means. 401 and 403: the session or the
 * password is no longer good and a person has to help. Anything else is the
 * installation failing to answer.
 */
function authStop(key: AccountKey, what: string, status: number): LiveStop {
  return status === 401 || status === 403
    ? new LiveStop('skipped', 'session_expired', `account ${key}: ${what} answered ${status}`)
    : new LiveStop('fail', 'no_answer', `account ${key}: ${what} answered ${status}`)
}

/**
 * Sign in with a password and store the session. Only where the installation
 * has no captcha: a dev or test stack. Everywhere else a person stores the
 * session once and the suite keeps it alive.
 */
async function storeSessionByPassword(env: LiveEnv, key: AccountKey): Promise<void> {
  const account = env.accounts[key]
  if (!account?.loginEmail || !account.loginPassword) {
    throw new LiveStop('skipped', 'session_expired', `account ${key}: no usable stored session`)
  }
  if (!env.allowedAccounts.includes(account.loginEmail.toLowerCase())) {
    throw new LiveStop(
      'blocked',
      'start_refused',
      `account ${key}: its sign-in address is not on LIVE_ALLOWED_ACCOUNTS`
    )
  }
  if (hasCaptcha(await runtimeConfig(env))) {
    throw new LiveStop(
      'skipped',
      'session_expired',
      `account ${key}: no usable stored session, and the sign-in has a captcha`
    )
  }
  const context = await playwrightRequest.newContext()
  try {
    const response = await context.post(`${env.apiUrl}/api/v1/auth/login`, {
      data: { email: account.loginEmail, password: account.loginPassword },
    })
    if (!response.ok()) throw authStop(key, 'sign-in', response.status())
    const state = await context.storageState()
    // The app renews an expired access cookie only when this hint is set.
    state.origins = [
      { origin: new URL(env.baseUrl).origin, localStorage: [{ name: 'sh', value: '1' }] },
    ]
    writePrivate(account.storagePath, JSON.stringify(state))
  } finally {
    await context.dispose()
  }
}

/**
 * Open the stored session of an account, behind the start lock: the addresses
 * must be on the host list, and the account the session belongs to must be on
 * the account list, a plain member, and not an impersonation. The lock is
 * here and not in a setup step, so no way of starting a journey gets past it.
 */
export async function openSession(env: LiveEnv, key: AccountKey): Promise<LiveSession> {
  refuseStart(env)
  const problem = env.accountProblems[key]
  if (problem) throw new LiveStop('blocked', 'start_refused', problem)
  const account = env.accounts[key]
  if (!account) {
    throw new LiveStop('skipped', 'not_configured', `LIVE_STORAGE_${key.toUpperCase()} is not set`)
  }
  if (!fs.existsSync(account.storagePath)) await storeSessionByPassword(env, key)

  let context = await playwrightRequest.newContext({ storageState: account.storagePath })
  let refreshedAt = 0
  const refresh = async (): Promise<void> => {
    const response = await context.post(`${env.apiUrl}/api/v1/auth/refresh`)
    if (!response.ok()) throw authStop(key, 'refresh', response.status())
    refreshedAt = Date.now()
  }

  try {
    try {
      await refresh()
    } catch (error) {
      // A stored session that ran out is replaced where the suite may sign in.
      if (classifyError(error).reason !== 'session_expired' || !account.loginPassword) throw error
      await context.dispose()
      await storeSessionByPassword(env, key)
      context = await playwrightRequest.newContext({ storageState: account.storagePath })
      await refresh()
    }
    const me = await context.get(`${env.apiUrl}/api/v1/auth/me`)
    if (!me.ok()) throw authStop(key, 'me', me.status())
    const email = allowedMember(env, (await me.json()) as Identity, `account ${key}`)
    // The refresh moved the cookie's expiry; keep the file in step, so the
    // stored session stays usable for as long as the suite keeps running.
    writePrivate(account.storagePath, JSON.stringify(await context.storageState()))

    return {
      key,
      email,
      storagePath: account.storagePath,
      async api() {
        if (Date.now() - refreshedAt > REFRESH_AFTER_MS) await refresh()
        return context
      },
      dispose: () => context.dispose(),
    }
  } catch (error) {
    await context.dispose().catch(() => undefined)
    throw error
  }
}

export interface Identity {
  user?: { email?: string; isAdmin?: boolean }
  impersonator?: unknown
}

/**
 * The second half of the start lock: who `/api/v1/auth/me` says is acting must
 * be on the account list, a plain member and not an impersonation. Returns
 * the account's address, lower case.
 */
export function allowedMember(env: LiveEnv, identity: Identity, who: string): string {
  const email = (identity.user?.email ?? '').toLowerCase()
  if (email === '' || !env.allowedAccounts.includes(email)) {
    throw new LiveStop('blocked', 'start_refused', `${who} is not on LIVE_ALLOWED_ACCOUNTS`)
  }
  if (identity.user?.isAdmin === true || identity.impersonator) {
    throw new LiveStop(
      'blocked',
      'start_refused',
      `${who}: the suite runs as a plain member, never as an administrator`
    )
  }
  return email
}

async function json<T>(
  api: APIRequestContext,
  method: 'get' | 'post' | 'delete',
  url: string,
  data?: unknown
): Promise<T> {
  const response = await api[method](url, data === undefined ? undefined : { data })
  if (!response.ok()) {
    throw new Error(
      `${method.toUpperCase()} ${new URL(url).pathname} answered ${response.status()}`
    )
  }
  return (await response.json()) as T
}

/** What the installation booked for the account today; null when it does not say. */
export async function todayCost(env: LiveEnv, session: LiveSession): Promise<number | null> {
  const response = await (await session.api()).get(`${env.apiUrl}/api/v1/usage/summary`)
  if (!response.ok()) return null
  const cost = Number(((await response.json()) as { todayCost?: string }).todayCost)
  return Number.isFinite(cost) ? cost : null
}

export interface ChatRow {
  id: number
  updatedAt: string
  firstMessagePreview: string | null
}

export interface MessageFile {
  id: number
  filename: string
}

export interface ChatMessage {
  id: number
  direction: 'IN' | 'OUT'
  text: string
  files?: MessageFile[]
  aiModels?: { chat?: { model?: string } } | null
}

export interface FileRow {
  id: number
  filename: string
  uploaded_at: number
}

export interface MemoryRow {
  id: number
  key: string
  value: string
}

export interface ConnectionRow {
  id: string
  source: string
  type: string
  name: string
  status: string
  /** The connection's settings, e.g. the folder a delivery goes to; never a secret. */
  config?: Record<string, unknown> | null
}

export class AppApi {
  constructor(
    private readonly env: LiveEnv,
    private readonly session: LiveSession
  ) {}

  private url(pathname: string): string {
    return `${this.env.apiUrl}${pathname}`
  }

  async chats(): Promise<ChatRow[]> {
    const api = await this.session.api()
    return (await json<{ chats: ChatRow[] }>(api, 'get', this.url('/api/v1/chats?archived=all')))
      .chats
  }

  /** Whether a chat has a public link, and the link's token. */
  async sharing(chatId: number): Promise<{ isShared: boolean; shareToken: string | null }> {
    const api = await this.session.api()
    return (
      await json<{ chat: { isShared: boolean; shareToken: string | null } }>(
        api,
        'get',
        this.url(`/api/v1/chats/${chatId}`)
      )
    ).chat
  }

  /** The messages of a chat, oldest first. */
  async messages(chatId: number): Promise<ChatMessage[]> {
    const api = await this.session.api()
    const body = await json<{ messages?: ChatMessage[] }>(
      api,
      'get',
      this.url(`/api/v1/chats/${chatId}/messages?limit=100`)
    )
    return body.messages ?? []
  }

  /**
   * The answer to the n-th message of the person as the installation stored
   * it, counted from 1. The page shows an answer as finished a moment before
   * it is stored. Where a turn stored more than one row, the last one counts.
   */
  async answer(chatId: number, nth: number): Promise<ChatMessage> {
    const deadline = Date.now() + STORED_WITHIN_MS
    for (;;) {
      const turns: ChatMessage[][] = []
      for (const message of await this.messages(chatId)) {
        if (message.direction === 'IN') turns.push([])
        else turns.at(-1)?.push(message)
      }
      const answer = turns[nth - 1]?.at(-1)
      if (answer) return answer
      if (Date.now() > deadline) {
        throw new LiveStop(
          'fail',
          'no_answer',
          `chat ${chatId} has no stored answer to message ${nth}`
        )
      }
      await new Promise((resolve) => setTimeout(resolve, 500))
    }
  }

  async files(search: string): Promise<FileRow[]> {
    const api = await this.session.api()
    const query = new URLSearchParams({ search, limit: '100' })
    return (await json<{ files: FileRow[] }>(api, 'get', this.url(`/api/v1/files?${query}`))).files
  }

  async downloadFile(fileId: number): Promise<Buffer> {
    const api = await this.session.api()
    const response = await api.get(this.url(`/api/v1/files/${fileId}/download`))
    if (!response.ok()) {
      throw new LiveStop('fail', 'file_missing', `file download answered ${response.status()}`)
    }
    return response.body()
  }

  private async delete(what: string, pathname: string): Promise<void> {
    const api = await this.session.api()
    const response = await api.delete(this.url(pathname))
    if (!response.ok() && response.status() !== 404) {
      throw new Error(`delete ${what} answered ${response.status()}`)
    }
  }

  deleteFile(fileId: number): Promise<void> {
    return this.delete('file', `/api/v1/files/${fileId}`)
  }

  async memories(): Promise<MemoryRow[]> {
    const api = await this.session.api()
    return (await json<{ memories: MemoryRow[] }>(api, 'get', this.url('/api/v1/user/memories')))
      .memories
  }

  deleteMemory(memoryId: number): Promise<void> {
    return this.delete('memory', `/api/v1/user/memories/${memoryId}`)
  }

  async profileTimezone(): Promise<string | null> {
    const api = await this.session.api()
    const body = await json<{ profile?: { timezone?: string } }>(
      api,
      'get',
      this.url('/api/v1/profile')
    )
    return body.profile?.timezone || null
  }

  /** What the newest approval that waits for the account would run; null without one. */
  async newestApproval(): Promise<string | null> {
    const api = await this.session.api()
    const { approvals } = await json<{ approvals: { id: number; tool: string }[] }>(
      api,
      'get',
      this.url('/api/v1/approvals?status=pending')
    )
    return approvals.sort((a, b) => b.id - a.id)[0]?.tool ?? null
  }

  async chatModelCount(): Promise<number> {
    const api = await this.session.api()
    const body = await json<{ models?: { CHAT?: unknown[] } }>(
      api,
      'get',
      this.url('/api/v1/config/models')
    )
    return body.models?.CHAT?.length ?? 0
  }

  async connections(): Promise<ConnectionRow[]> {
    const api = await this.session.api()
    return (
      await json<{ connections: ConnectionRow[] }>(api, 'get', this.url('/api/v1/connections'))
    ).connections
  }

  async createConnection(payload: {
    name: string
    type: 'webdav' | 'caldav'
    secret: string
    config: Record<string, string>
  }): Promise<ConnectionRow> {
    const api = await this.session.api()
    return (
      await json<{ connection: ConnectionRow }>(
        api,
        'post',
        this.url('/api/v1/connections'),
        payload
      )
    ).connection
  }

  async testConnection(id: string): Promise<ConnectionRow> {
    const api = await this.session.api()
    return (
      await json<{ connection: ConnectionRow }>(
        api,
        'post',
        this.url(`/api/v1/connections/${id}/test`)
      )
    ).connection
  }

  deleteConnection(id: string): Promise<void> {
    return this.delete('connection', `/api/v1/connections/${id}`)
  }

  /**
   * Delete a chat of the suite together with the files its messages carry.
   * A chat that has messages and does not start with the suite's mark is not
   * the suite's: it stays, and the caller hears about it.
   */
  async deleteOwnChat(chatId: number): Promise<void> {
    const api = await this.session.api()
    const response = await api.get(this.url(`/api/v1/chats/${chatId}/messages?limit=100`))
    if (response.status() === 404) return
    if (!response.ok()) throw new Error(`messages of chat ${chatId} answered ${response.status()}`)
    const messages = ((await response.json()) as { messages?: ChatMessage[] }).messages ?? []
    const first = messages.find((message) => message.direction === 'IN')
    if (messages.length > 0 && first?.text.startsWith(OWN_PREFIX) !== true) {
      throw new Error(`chat ${chatId} does not start with ${OWN_PREFIX}: it stays`)
    }
    const fileIds = new Set<number>()
    for (const message of messages) {
      for (const file of message.files ?? []) fileIds.add(file.id)
    }
    await this.delete('chat', `/api/v1/chats/${chatId}`)
    for (const fileId of fileIds) await this.deleteFile(fileId)
  }

  /**
   * Delete what an earlier run left behind: chats and files that carry the
   * suite's mark and are older than an hour, the suite's own connections of
   * an earlier hour, and memories that carry the memory mark (of any age: a
   * stale one would answer the next memory check). Nothing else of the
   * account is touched. One leftover that cannot be deleted does not keep the
   * others. Returns what failed.
   */
  async sweepLeftovers(now = Date.now()): Promise<string[]> {
    const removals: [string, () => Promise<void>][] = []
    for (const chat of await this.chats()) {
      const own = (chat.firstMessagePreview ?? '').startsWith(OWN_PREFIX)
      if (own && now - Date.parse(chat.updatedAt) > STALE_AFTER_MS) {
        removals.push([`chat ${chat.id}`, () => this.deleteOwnChat(chat.id)])
      }
    }
    for (const file of await this.files(OWN_PREFIX)) {
      if (file.filename.startsWith(OWN_PREFIX) && now - file.uploaded_at * 1000 > STALE_AFTER_MS) {
        removals.push([`file ${file.id}`, () => this.deleteFile(file.id)])
      }
    }
    for (const memory of await this.memories()) {
      if (memory.value.toLowerCase().includes(MEMORY_MARK)) {
        removals.push([`memory ${memory.id}`, () => this.deleteMemory(memory.id)])
      }
    }
    for (const connection of await this.connections()) {
      const createdAt = connectionCreatedAt(connection.name)
      if (connection.source === 'registry' && createdAt !== null) {
        if (now - createdAt > STALE_AFTER_MS) {
          removals.push([`connection ${connection.id}`, () => this.deleteConnection(connection.id)])
        }
      }
    }
    return removeAll(removals)
  }
}

/**
 * Part of every name the memory check plants, so the sweep can tell the
 * suite's memories from a person's.
 */
export const MEMORY_MARK = 'qalive'

/** `qa-live nextcloud folder 1797103881000`: the suite's connections carry their birth. */
export function connectionName(
  target: string,
  kind: 'folder' | 'calendar',
  now = Date.now()
): string {
  return `${OWN_PREFIX} ${target} ${kind} ${now}`
}

function connectionCreatedAt(name: string): number | null {
  const match = new RegExp(`^${OWN_PREFIX} \\w+ (?:folder|calendar) (\\d{13})$`).exec(name)
  return match ? Number(match[1]) : null
}

/** The id of the chat the page has open. */
export async function activeChatId(page: Page): Promise<number> {
  const raw = await page.evaluate(() => window.localStorage.getItem('synaplan_active_chat_id'))
  const id = Number(raw)
  if (!Number.isInteger(id) || id <= 0) throw new Error('the page has no active chat')
  return id
}
