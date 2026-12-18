/**
 * The live suite's environment contract, read in one place.
 *
 * The contract itself (every variable, what it means, its default) is the
 * header of ../playwright.live.config.ts. No value of it belongs in the
 * repository: addresses, accounts, sessions, keys and app passwords live
 * where the suite runs.
 */
import fs from 'fs'
import os from 'os'
import path from 'path'
import { fileURLToPath } from 'url'

const SUPPORT_DIR = path.dirname(fileURLToPath(import.meta.url))
const E2E_DIR = path.resolve(SUPPORT_DIR, '..', '..')

/**
 * The accounts the suite acts as, by role: `core` walks the working day
 * without any connected system, `connect` owns the connections to test clouds.
 */
export const ACCOUNT_KEYS = ['core', 'connect'] as const
export type AccountKey = (typeof ACCOUNT_KEYS)[number]

export interface LiveAccount {
  key: AccountKey
  /** Playwright storageState file of the signed-in account. */
  storagePath: string
  /** Sign-in for installations without a captcha, used when the file is missing. */
  loginEmail: string | null
  loginPassword: string | null
}

export interface CloudTarget {
  key: 'opencloud' | 'nextcloud'
  webdavUrl: string
  caldavUrl: string | null
  user: string
  appPassword: string
}

/** The suite's own access to the Dropbox of the `connect` account (support/dropbox.ts). */
export interface DropboxTarget {
  appKey: string
  refreshToken: string
}

/**
 * The suite's own access to the Microsoft mailbox of the `connect` account
 * (support/microsoft.ts). The refresh token lives in a file, because
 * Microsoft hands out a new one with every use and the suite writes it back.
 */
export interface MicrosoftTarget {
  clientId: string
  /** Where the mailbox signs in: `consumers` for a personal Microsoft account. */
  tenant: string
  tokenFile: string
}

export interface LiveEnv {
  baseUrl: string
  apiUrl: string
  baseHost: string
  /** Why the suite must not start at all; empty when it may. */
  startProblems: string[]
  allowedAccounts: string[]
  accounts: Partial<Record<AccountKey, LiveAccount>>
  /** Why an account is unusable although its variable is set; null when fine. */
  accountProblems: Partial<Record<AccountKey, string>>
  clouds: CloudTarget[]
  dropbox: DropboxTarget | null
  microsoft: MicrosoftTarget | null
  apiKey: string | null
  /** Expected servers behind the address: their names, or only how many. */
  nodeNames: string[]
  nodeCount: number
  dailyBudget: number
  runId: string
  /** Start of every chat of this run. */
  marker: string
  trigger: string
  resultsFile: string
  outputDir: string
}

const LOCAL_HOSTS = ['localhost', '127.0.0.1']
const DEFAULT_BASE_URL = 'http://localhost:5173'
const DEFAULT_DAILY_BUDGET = 2
const TRIGGERS = ['deploy', 'daily', 'weekly', 'manual', 'confirm', 'recheck']
/** A run id is part of chat texts, file names and WebDAV paths. */
const RUN_ID = /^[A-Za-z0-9._-]{1,40}$/

/** Marks everything the suite creates; the sweep deletes nothing without it. */
export const OWN_PREFIX = 'qa-live'

function value(name: string): string | null {
  const raw = process.env[name]
  if (raw === undefined) return null
  const trimmed = raw.trim()
  return trimmed === '' ? null : trimmed
}

function list(name: string): string[] {
  return (value(name) ?? '')
    .split(',')
    .map((entry) => entry.trim().toLowerCase())
    .filter((entry) => entry !== '')
}

function withoutTrailingSlash(url: string): string {
  return url.replace(/\/+$/, '')
}

/** A run id that is safe in a chat text, a file name and a WebDAV path. */
export function defaultRunId(now = new Date()): string {
  return now
    .toISOString()
    .replace(/[-:]/g, '')
    .replace(/\.\d+Z$/, '')
    .replace('T', '-')
}

/**
 * True when the path lies in a git checkout, whichever one. Session files and
 * traces hold cookies and passwords: they never lie in a repository, not even
 * in an ignored folder.
 */
function inRepository(target: string): boolean {
  let dir = path.dirname(target)
  for (;;) {
    if (fs.existsSync(path.join(dir, '.git'))) return true
    const parent = path.dirname(dir)
    if (parent === dir) return false
    dir = parent
  }
}

function account(key: AccountKey): { account?: LiveAccount; problem?: string } {
  const upper = key.toUpperCase()
  const storage = value(`LIVE_STORAGE_${upper}`)
  if (!storage) return {}
  const storagePath = path.resolve(storage)
  if (inRepository(storagePath)) {
    return { problem: `LIVE_STORAGE_${upper} points into a repository` }
  }
  return {
    account: {
      key,
      storagePath,
      loginEmail: value(`LIVE_LOGIN_${upper}_EMAIL`),
      loginPassword: value(`LIVE_LOGIN_${upper}_PASSWORD`),
    },
  }
}

function cloud(key: CloudTarget['key']): CloudTarget | null {
  const upper = key.toUpperCase()
  const webdavUrl = value(`LIVE_${upper}_WEBDAV_URL`)
  const user = value(`LIVE_${upper}_USER`)
  const appPassword = value(`LIVE_${upper}_APP_PASSWORD`)
  if (!webdavUrl || !user || !appPassword) return null
  const caldavUrl = value(`LIVE_${upper}_CALDAV_URL`)
  return {
    key,
    webdavUrl: withoutTrailingSlash(webdavUrl),
    caldavUrl: caldavUrl ? withoutTrailingSlash(caldavUrl) : null,
    user,
    appPassword,
  }
}

function dropbox(): DropboxTarget | null {
  const appKey = value('LIVE_DROPBOX_APP_KEY')
  const refreshToken = value('LIVE_DROPBOX_REFRESH_TOKEN')
  return appKey && refreshToken ? { appKey, refreshToken } : null
}

/** A directory name or id as Microsoft's sign-in address takes it. */
const TENANT = /^[A-Za-z0-9.-]{1,64}$/

function microsoft(): { target: MicrosoftTarget | null; problem?: string } {
  const clientId = value('LIVE_M365_CLIENT_ID')
  const tokenFile = value('LIVE_M365_TOKEN_FILE')
  if (!clientId || !tokenFile) return { target: null }
  const tenant = value('LIVE_M365_TENANT') ?? 'consumers'
  if (!TENANT.test(tenant)) return { target: null, problem: 'LIVE_M365_TENANT is no directory' }
  const file = path.resolve(tokenFile)
  // The suite writes the token there on every run.
  if (inRepository(file)) {
    return { target: null, problem: 'LIVE_M365_TOKEN_FILE points into a repository' }
  }
  return { target: { clientId, tenant, tokenFile: file } }
}

function apiUrlFor(baseUrl: string): string {
  const explicit = value('LIVE_API_URL')
  if (explicit) return withoutTrailingSlash(explicit)
  // The dev stack serves the app from Vite and the API from the backend port.
  const url = new URL(baseUrl)
  if (LOCAL_HOSTS.includes(url.hostname) && url.port === '5173') {
    return `${url.protocol}//${url.hostname}:8000`
  }
  return baseUrl
}

export function loadLiveEnv(): LiveEnv {
  const baseUrl = withoutTrailingSlash(value('LIVE_BASE_URL') ?? DEFAULT_BASE_URL)
  const apiUrl = apiUrlFor(baseUrl)
  const baseHost = new URL(baseUrl).hostname.toLowerCase()
  const apiHost = new URL(apiUrl).hostname.toLowerCase()
  const listedHosts = list('LIVE_ALLOWED_HOSTS')
  const allowedHosts = listedHosts.length > 0 ? listedHosts : LOCAL_HOSTS
  const allowedAccounts = list('LIVE_ALLOWED_ACCOUNTS')
  const runId = value('LIVE_RUN_ID') ?? defaultRunId()
  const outputDir = path.resolve(
    value('LIVE_OUTPUT_DIR') ?? path.join(os.tmpdir(), 'synaplan-live', 'output')
  )

  const startProblems: string[] = []
  // Every request goes to one of these two addresses; both must be allowed.
  for (const [name, host] of [
    ['LIVE_BASE_URL', baseHost],
    ['LIVE_API_URL', apiHost],
  ]) {
    if (!allowedHosts.includes(host)) {
      startProblems.push(`the host of ${name} is not on LIVE_ALLOWED_HOSTS`)
    }
  }
  if (allowedAccounts.length === 0) startProblems.push('LIVE_ALLOWED_ACCOUNTS is empty')
  if (!RUN_ID.test(runId)) {
    startProblems.push('LIVE_RUN_ID may hold letters, digits, dot, dash and underscore only')
  }
  if (inRepository(path.join(outputDir, 'trace'))) {
    startProblems.push('LIVE_OUTPUT_DIR points into a repository')
  }
  const mailbox = microsoft()
  if (mailbox.problem) startProblems.push(mailbox.problem)

  const accounts: LiveEnv['accounts'] = {}
  const accountProblems: LiveEnv['accountProblems'] = {}
  for (const key of ACCOUNT_KEYS) {
    const found = account(key)
    if (found.account) accounts[key] = found.account
    if (found.problem) accountProblems[key] = found.problem
  }

  const nodes = value('LIVE_NODES')
  const nodesIsCount = nodes !== null && /^\d+$/.test(nodes)
  const nodeNames = nodes !== null && !nodesIsCount ? list('LIVE_NODES') : []

  const budget = Number(value('LIVE_DAILY_BUDGET') ?? DEFAULT_DAILY_BUDGET)
  const trigger = value('LIVE_TRIGGER') ?? 'manual'

  return {
    baseUrl,
    apiUrl,
    baseHost,
    startProblems,
    allowedAccounts,
    accounts,
    accountProblems,
    clouds: [cloud('opencloud'), cloud('nextcloud')].filter(
      (target): target is CloudTarget => target !== null
    ),
    dropbox: dropbox(),
    microsoft: mailbox.target,
    apiKey: value('LIVE_API_KEY'),
    nodeNames,
    nodeCount: nodesIsCount ? Math.max(1, Number(nodes)) : Math.max(1, nodeNames.length),
    dailyBudget: Number.isFinite(budget) && budget >= 0 ? budget : DEFAULT_DAILY_BUDGET,
    runId,
    marker: `${OWN_PREFIX} ${runId}`,
    trigger: TRIGGERS.includes(trigger) ? trigger : 'manual',
    resultsFile: path.resolve(
      value('LIVE_RESULTS_FILE') ?? path.join(E2E_DIR, 'reports', 'live', 'last-run.json')
    ),
    outputDir,
  }
}
