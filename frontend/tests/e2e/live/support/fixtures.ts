/**
 * Fixtures of the live suite.
 *
 * A journey imports `test` from here. It gets the environment, a session per
 * account behind the start lock, `check()` to record one catalog check, and
 * `own` to register what it creates, so it is deleted when the test ends,
 * whether it passed or not.
 */
import { test as base, type TestInfo } from '@playwright/test'
import { loadLiveEnv, type AccountKey, type LiveEnv } from './env'
import { AppApi, openSession, refuseStart, removeAll, todayCost, type LiveSession } from './app'
import { LiveStop, RESULT_ANNOTATION, classifyError, type CheckResult } from './results'

export interface CheckOptions {
  /**
   * The check makes a model call. It starts only behind the lock of the
   * account that pays and while that account is under the daily budget.
   */
  model?: boolean
  /** The account that pays, when the journey has no account of its own. */
  account?: AccountKey
  /**
   * A failure is recorded, but the test goes on: for a step that must not
   * keep the checks after it from running.
   */
  soft?: boolean
}

export type Check = (id: string, options: CheckOptions, body: () => Promise<void>) => Promise<void>

/** What a test created and has to delete again. */
export interface Own {
  /** A chat that starts with the suite's mark, with the files its messages carry. */
  chat(chatId: number): void
  file(fileId: number): void
  memory(memoryId: number): void
  /** Anything else, e.g. a file the suite planted in a test cloud. */
  later(remove: () => Promise<void>): void
}

interface SessionPool {
  get(key: AccountKey): Promise<LiveSession>
}

/** Set per journey in the configuration's projects. */
export interface LiveOptions {
  /** The account the journey's browser is signed in as; null for a visitor. */
  account: AccountKey | null
}

interface TestFixtures extends LiveOptions {
  /** The API of the test's account. */
  app: AppApi
  check: Check
  own: Own
}

interface WorkerFixtures {
  live: LiveEnv
  sessions: SessionPool
}

function record(testInfo: TestInfo, result: CheckResult): void {
  testInfo.annotations.push({ type: RESULT_ANNOTATION, description: JSON.stringify(result) })
}

/**
 * The session of an account, or the end of the test: a missing or expired
 * session skips it with that reason, a refused one fails it.
 */
async function sessionOrSkip(
  sessions: SessionPool,
  key: AccountKey,
  testInfo: TestInfo
): Promise<LiveSession> {
  try {
    return await sessions.get(key)
  } catch (error) {
    const { state, reason } = classifyError(error)
    if (state === 'skipped') testInfo.skip(true, reason)
    throw error
  }
}

export const test = base.extend<TestFixtures, WorkerFixtures>({
  live: [
    // eslint-disable-next-line no-empty-pattern
    async ({}, use) => {
      const env = loadLiveEnv()
      // Before the first request of any kind.
      refuseStart(env)
      await use(env)
    },
    { scope: 'worker' },
  ],

  sessions: [
    async ({ live }, use) => {
      const open = new Map<AccountKey, Promise<LiveSession>>()
      await use({
        get(key) {
          let session = open.get(key)
          if (!session) {
            session = openSession(live, key)
            open.set(key, session)
          }
          return session
        },
      })
      for (const session of open.values()) {
        const settled = await session.then(
          (value) => value,
          () => null
        )
        await settled?.dispose()
      }
    },
    { scope: 'worker' },
  ],

  account: [null, { option: true }],

  storageState: async ({ account, sessions }, use, testInfo) => {
    await use(
      account
        ? (await sessionOrSkip(sessions, account, testInfo)).storagePath
        : { cookies: [], origins: [] }
    )
  },

  page: async ({ page, account, live }, use, testInfo) => {
    if (account) {
      // The stored access cookie is minutes old by now. Renew it in the
      // browser's own cookie jar, so the first page load is signed in.
      const response = await page.request.post(`${live.apiUrl}/api/v1/auth/refresh`)
      if (response.status() === 401 || response.status() === 403) {
        testInfo.skip(true, 'session_expired')
      }
      if (!response.ok()) {
        throw new LiveStop('fail', 'no_answer', `refresh answered ${response.status()}`)
      }
    }
    await use(page)
  },

  app: async ({ account, sessions, live }, use, testInfo) => {
    if (!account) throw new Error('this journey has no account: set it on its project')
    await use(new AppApi(live, await sessionOrSkip(sessions, account, testInfo)))
  },

  own: async ({ account, sessions, live }, use, testInfo) => {
    const chats = new Set<number>()
    const files = new Set<number>()
    const memories = new Set<number>()
    const others: (() => Promise<void>)[] = []
    await use({
      chat: (chatId) => chats.add(chatId),
      file: (fileId) => files.add(fileId),
      memory: (memoryId) => memories.add(memoryId),
      later: (remove) => others.push(remove),
    })

    const removals: [string, () => Promise<void>][] = []
    if (account && chats.size + files.size + memories.size > 0) {
      const app = new AppApi(live, await sessions.get(account))
      for (const chatId of chats) removals.push([`chat ${chatId}`, () => app.deleteOwnChat(chatId)])
      for (const fileId of files) removals.push([`file ${fileId}`, () => app.deleteFile(fileId)])
      for (const memoryId of memories) {
        removals.push([`memory ${memoryId}`, () => app.deleteMemory(memoryId)])
      }
    }
    for (const remove of others.reverse()) removals.push(['target', remove])
    const failures = await removeAll(removals)
    if (failures.length > 0) {
      // The checks keep their own result; the run says that it left something.
      testInfo.annotations.push({ type: 'live-runner', description: 'cleanup_failed' })
      throw new Error(`cleanup failed: ${failures.join('; ')}`)
    }
  },

  check: async ({ account, sessions, live }, use, testInfo) => {
    const check: Check = async (id, options, body) => {
      const startedAt = new Date()
      // A visitor's check (the guest chat) is paid by no account and has no budget.
      const payer = options.model ? (options.account ?? account) : null
      let session: LiveSession | null = null
      let before: number | null = null
      const result = (
        state: CheckResult['state'],
        reason: CheckResult['reason'],
        cost: number | null
      ) =>
        record(testInfo, {
          id,
          state,
          reason,
          duration_ms: Date.now() - startedAt.getTime(),
          cost,
          checked_at: startedAt.toISOString(),
        })

      const spent = async (): Promise<number | null> => {
        if (!session || before === null) return null
        // Reading the counter must not replace the check's own result.
        const after = await todayCost(live, session).catch(() => null)
        // A run across midnight sees the counter start again.
        return after === null || after < before ? null : Number((after - before).toFixed(6))
      }

      try {
        if (payer) {
          session = await sessions.get(payer)
          before = await todayCost(live, session).catch(() => null)
          if (before === null) {
            throw new LiveStop('skipped', 'budget_unknown', 'the cost counter does not answer')
          }
          if (before >= live.dailyBudget) {
            throw new LiveStop('skipped', 'budget_exceeded', 'the daily budget is used up')
          }
        }
        await body()
      } catch (error) {
        // After the test's time is up the page is closed under the check;
        // whatever that throws, the check ran out of time.
        const { state, reason } =
          testInfo.status === 'timedOut'
            ? { state: 'fail' as const, reason: 'timeout' as const }
            : classifyError(error)
        result(state, reason, await spent())
        if (state === 'skipped') testInfo.skip(true, reason)
        if (options.soft) return
        throw error
      }
      result('pass', null, await spent())
    }
    await use(check)
  },
})

export { expect } from '@playwright/test'
