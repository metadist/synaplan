/**
 * What a live check can end as, shared by the fixtures (which record it) and
 * the reporter (which writes the result file).
 */

/**
 * - pass: the check saw its result.
 * - fail: the installation did the wrong thing.
 * - blocked: a precondition outside the installation is missing (the test
 *   cloud is down, a connection needs a person, the start lock refused).
 * - skipped: the check did not apply or did not start (target not
 *   configured, guest limit, daily budget reached, session gone, an access of
 *   the suite's own refused).
 */
export type CheckState = 'pass' | 'fail' | 'blocked' | 'skipped'

/** A fixed list, so the file can be shown as it is. No free text. */
export const CHECK_REASONS = [
  'timeout',
  'no_answer',
  'error_notice',
  'wrong_content',
  'file_missing',
  'event_missing',
  'node_missing',
  'session_expired',
  // An access of the suite's own (API key, refresh token) that the target no
  // longer takes: a person renews it on the runner's box. Not `reauth_required`,
  // which says the installation's own connection needs a person.
  'access_expired',
  'budget_exceeded',
  'budget_unknown',
  'reauth_required',
  'target_down',
  'guest_limit',
  'not_configured',
  'not_applicable',
  'start_refused',
  'prerequisite_failed',
  'cleanup_failed',
  'not_run',
  'unexpected',
] as const
export type CheckReason = (typeof CHECK_REASONS)[number]

export interface CheckResult {
  id: string
  state: CheckState
  reason: CheckReason | null
  duration_ms: number
  /** Cost the installation booked for the account during the check; null when unknown. */
  cost: number | null
  checked_at: string
}

/** Annotation types the fixtures write and the reporter reads. */
export const RESULT_ANNOTATION = 'live-result'
export const RUN_ANNOTATION = 'live-run'

/** At the start of the message, after the error's name when Playwright adds it. */
const STOP_MARK = /^(?:\w+: )?\[live:(fail|blocked|skipped):([a-z_]+)\]/

/**
 * Ends a check with a state and a reason from the fixed list. The message
 * carries both, so the reporter can still read them when the error comes out
 * of a fixture, before any check recorded itself.
 */
export class LiveStop extends Error {
  constructor(
    public readonly state: Exclude<CheckState, 'pass'>,
    public readonly reason: CheckReason,
    detail: string
  ) {
    super(`[live:${state}:${reason}] ${detail}`)
    this.name = 'LiveStop'
  }
}

/** Fail the running check with a reason when the condition does not hold. */
export function must(condition: boolean, reason: CheckReason, detail: string): asserts condition {
  if (!condition) throw new LiveStop('fail', reason, detail)
}

export function stopFromMessage(
  message: string
): { state: Exclude<CheckState, 'pass'>; reason: CheckReason } | null {
  const match = STOP_MARK.exec(message)
  const reason = CHECK_REASONS.find((entry) => entry === match?.[2])
  if (!match || !reason) return null
  return { state: match[1] as Exclude<CheckState, 'pass'>, reason }
}

/** State and reason for an error a check did not raise itself. */
export function classifyError(error: unknown): {
  state: Exclude<CheckState, 'pass'>
  reason: CheckReason
} {
  const message = error instanceof Error ? error.message : String(error)
  const stop = stopFromMessage(message)
  if (stop) return stop
  if (message.includes('ended in error state')) return { state: 'fail', reason: 'error_notice' }
  // An assertion on the page: it did not show what the check expects.
  if (/expect\(.*\).*failed/.test(message)) return { state: 'fail', reason: 'wrong_content' }
  if (/Timeout \d+ms exceeded|Test timeout of \d+ms exceeded/.test(message)) {
    return { state: 'fail', reason: 'timeout' }
  }
  return { state: 'fail', reason: 'unexpected' }
}

const LEADING_IDS = /^(?:(?:RUN|AUTH|NODE|CORE|UC|OC|NC|DBX|O365)-\d{2}\s+)+/

/**
 * The catalog ids a test title starts with, in order. A test that runs two
 * checks one after the other names both: `CORE-02 CORE-03 a chat answers …`.
 */
export function checkIdsOf(title: string): string[] {
  const leading = LEADING_IDS.exec(title)
  return leading ? leading[0].trim().split(/\s+/) : []
}

/**
 * The use cases of the catalog a check proves, where the check has an id of
 * its own. A use case without such a check (UC-06, UC-07) is a row itself.
 */
const USE_CASES: Record<string, string[]> = {
  'CORE-04': ['UC-01'],
  'CORE-05': ['UC-02'],
  'CORE-06': ['UC-10'],
  'CORE-07': ['UC-40'],
  'CORE-09': ['UC-05'],
  'DBX-02': ['UC-20'],
  'OC-03': ['UC-21'],
  'OC-04': ['UC-24'],
  'NC-03': ['UC-21'],
  'NC-04': ['UC-24'],
  'NC-05': ['UC-10'],
  'O365-02': ['UC-10'],
  'O365-03': ['UC-12'],
}

export function useCasesOf(id: string): string[] {
  return USE_CASES[id] ?? []
}

export function groupOf(
  id: string
): 'runner' | 'core' | 'opencloud' | 'nextcloud' | 'dropbox' | 'o365' {
  if (id.startsWith('RUN-')) return 'runner'
  if (id.startsWith('OC-')) return 'opencloud'
  if (id.startsWith('NC-')) return 'nextcloud'
  if (id.startsWith('DBX-')) return 'dropbox'
  if (id.startsWith('O365-')) return 'o365'
  return 'core'
}
