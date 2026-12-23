/**
 * Writes the result of a live run as one JSON file (LIVE_RESULTS_FILE), for a
 * status page to read. It lists the checks of this run only; a run narrowed
 * with --grep lists only those.
 *
 * {
 *   "format": 1,
 *   "run": {
 *     "id": "20261212-183000",       run id (LIVE_RUN_ID)
 *     "trigger": "manual",           deploy | daily | weekly | manual | confirm | recheck
 *     "started_at": "…", "finished_at": "…",   ISO 8601, UTC
 *     "version": "6.0.0" | null,     build.version of the installation
 *     "cost": 0.12                   sum of the known check costs
 *   },
 *   "runner": {                      the suite itself, not the installation
 *     "ok": true,
 *     "reasons": []                  e.g. start_refused, session_expired,
 *   },                               access_expired, budget_exceeded,
 *                                    budget_unknown, cleanup_failed
 *   "checks": [
 *     {
 *       "id": "CORE-04",             catalog id
 *       "group": "core",             runner | core | opencloud | nextcloud | dropbox | o365
 *       "use_cases": ["UC-01"],      use cases of the catalog this check proves
 *       "journey": "workday",        Playwright project
 *       "account": "core",           core | connect: the account the journey is
 *                                    signed in as; null without a signed-in browser
 *       "state": "pass",             pass | fail | blocked | skipped
 *       "reason": null,              one word from the fixed list in results.ts
 *       "duration_ms": 8123,
 *       "cost": 0.004 | null,        booked for the account during the check
 *       "checked_at": "…"            ISO 8601, UTC
 *     }
 *   ]
 * }
 *
 * The file holds no account, address, sentence, answer or error text. Those
 * stay in Playwright's own output (LIVE_OUTPUT_DIR; keep it private).
 * A check that did not start because of the budget or a lost session, or did
 * not start or end because an access of the suite's own is no longer taken,
 * is `skipped` with that reason and also listed under runner.reasons, so a
 * page can keep its previous result instead of turning the installation red.
 */
import fs from 'fs'
import path from 'path'
import type { FullConfig, Reporter, Suite, TestCase, TestResult } from '@playwright/test/reporter'
import { loadLiveEnv } from './env'
import {
  RESULT_ANNOTATION,
  RUN_ANNOTATION,
  checkIdsOf,
  classifyError,
  groupOf,
  useCasesOf,
  type CheckReason,
  type CheckResult,
  type CheckState,
} from './results'

interface CheckRow extends CheckResult {
  group: string
  use_cases: string[]
  journey: string
  account: string | null
}

/** Reasons that say the suite needs help, whatever state the check has. */
const RUNNER_REASONS: CheckReason[] = [
  'start_refused',
  'session_expired',
  'access_expired',
  'budget_exceeded',
  'budget_unknown',
  'cleanup_failed',
]

function recorded(result: TestResult): Map<string, CheckResult> {
  const byId = new Map<string, CheckResult>()
  for (const annotation of result.annotations) {
    if (annotation.type !== RESULT_ANNOTATION || !annotation.description) continue
    const row = JSON.parse(annotation.description) as CheckResult
    byId.set(row.id, row)
  }
  return byId
}

function skipReason(result: TestResult): CheckReason {
  const skip = result.annotations.find((annotation) => annotation.type === 'skip')
  return (skip?.description as CheckReason | undefined) ?? 'not_applicable'
}

class LiveResultsReporter implements Reporter {
  private readonly env = loadLiveEnv()
  private startedAt = new Date()
  private tests: TestCase[] = []
  private readonly results = new Map<string, TestResult>()

  onBegin(_config: FullConfig, suite: Suite): void {
    this.startedAt = new Date()
    this.tests = suite.allTests()
  }

  onTestEnd(test: TestCase, result: TestResult): void {
    this.results.set(test.id, result)
  }

  onEnd(): void {
    // Nothing ran (`--list`, or a filter that matches no check): keep the
    // result of the last real run.
    if (this.results.size === 0) return
    const finishedAt = new Date()
    const checks: CheckRow[] = []
    const runnerReasons = new Set<CheckReason>()
    let version: string | null = null

    for (const test of this.tests) {
      const result = this.results.get(test.id)
      const project = test.parent.project()
      const journey = project?.name ?? ''
      const account = (project?.use as { account?: string | null } | undefined)?.account ?? null
      for (const row of this.rowsOf(test, result, finishedAt)) {
        checks.push({
          ...row,
          group: groupOf(row.id),
          use_cases: useCasesOf(row.id),
          journey,
          account,
        })
        if (row.reason && RUNNER_REASONS.includes(row.reason)) runnerReasons.add(row.reason)
        if (groupOf(row.id) === 'runner' && row.state !== 'pass' && row.reason) {
          runnerReasons.add(row.reason)
        }
      }
      for (const annotation of result?.annotations ?? []) {
        if (annotation.type === RUN_ANNOTATION && annotation.description) {
          version = (JSON.parse(annotation.description) as { version: string | null }).version
        }
        if (annotation.type === 'live-runner' && annotation.description) {
          runnerReasons.add(annotation.description as CheckReason)
        }
      }
    }

    const knownCosts = checks.map((row) => row.cost).filter((cost): cost is number => cost !== null)
    const report = {
      format: 1,
      run: {
        id: this.env.runId,
        trigger: this.env.trigger,
        started_at: this.startedAt.toISOString(),
        finished_at: finishedAt.toISOString(),
        version,
        cost: Number(knownCosts.reduce((sum, cost) => sum + cost, 0).toFixed(6)),
      },
      runner: { ok: runnerReasons.size === 0, reasons: [...runnerReasons] },
      checks,
    }

    fs.mkdirSync(path.dirname(this.env.resultsFile), { recursive: true })
    const partial = `${this.env.resultsFile}.partial`
    fs.writeFileSync(partial, `${JSON.stringify(report, null, 2)}\n`)
    fs.renameSync(partial, this.env.resultsFile)
  }

  /** One row per catalog id in the test title. */
  private rowsOf(test: TestCase, result: TestResult | undefined, now: Date): CheckResult[] {
    const ids = checkIdsOf(test.title)
    const empty = (id: string, state: CheckState, reason: CheckReason): CheckResult => ({
      id,
      state,
      reason,
      duration_ms: 0,
      cost: null,
      checked_at: (result?.startTime ?? now).toISOString(),
    })

    // Never started: a project it depends on failed, or the run was cut short.
    if (!result || result.status === 'interrupted') {
      return ids.map((id) => empty(id, 'blocked', 'not_run'))
    }

    const byId = recorded(result)
    const rows: CheckResult[] = []
    let stopped: CheckResult | null = null
    for (const id of ids) {
      const own = byId.get(id)
      if (own) {
        rows.push(own)
        if (own.state !== 'pass') stopped = own
        continue
      }
      if (result.status === 'skipped') {
        rows.push(empty(id, 'skipped', stopped?.reason ?? skipReason(result)))
      } else if (stopped) {
        // An earlier check of the same test ended it.
        rows.push(
          empty(
            id,
            stopped.state === 'fail' ? 'blocked' : stopped.state,
            stopped.state === 'fail' ? 'prerequisite_failed' : (stopped.reason ?? 'unexpected')
          )
        )
      } else if (result.status === 'passed') {
        // Named in the title but never recorded: a mistake in the journey.
        stopped = empty(id, 'fail', 'unexpected')
        rows.push(stopped)
      } else {
        // The test died outside a check: in a fixture, or on its timeout.
        const cause =
          result.status === 'timedOut'
            ? { state: 'fail' as const, reason: 'timeout' as const }
            : classifyError(result.errors.map((error) => error.message ?? '').join('\n'))
        stopped = { ...empty(id, cause.state, cause.reason), duration_ms: result.duration }
        rows.push(stopped)
      }
    }
    return rows
  }
}

export default LiveResultsReporter
