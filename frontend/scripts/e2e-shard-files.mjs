#!/usr/bin/env node
// Prints the spec files of one E2E shard, balanced by measured run time.
//
//   node scripts/e2e-shard-files.mjs 2/5 -- --project=chromium --grep @ci
//
// Playwright's own --shard splits by test COUNT, so one shard can carry more
// than twice the test-seconds of another. This script asks Playwright which
// files the given filters select (`--list`), then spreads those files over
// the shards by the seconds in tests/e2e/shard-weights.json.
//
// Every listed file lands in exactly one shard. A file missing from the
// weights gets the median weight, so a new spec is never left out; a stale
// weight costs balance, not coverage.
//
// Refresh the weights from the JSON reports of a CI run (one per shard). The
// reports of several runs give the median per file, which is steadier:
//
//   node scripts/e2e-shard-files.mjs --weights results-1.json results-2.json ...

import { spawnSync } from 'node:child_process'
import { readFileSync, writeFileSync } from 'node:fs'
import { dirname, join, relative, resolve } from 'node:path'
import { fileURLToPath, pathToFileURL } from 'node:url'

const FRONTEND = resolve(dirname(fileURLToPath(import.meta.url)), '..')
const E2E_DIR = join(FRONTEND, 'tests', 'e2e')
const TEST_DIR = join(E2E_DIR, 'tests')
const WEIGHTS_FILE = join(E2E_DIR, 'shard-weights.json')
const CONFIG = 'tests/e2e/playwright.config.ts'

function median(values) {
  if (values.length === 0) return 1
  const sorted = [...values].sort((a, b) => a - b)
  return sorted[Math.floor(sorted.length / 2)]
}

/**
 * Longest file first, each into the lightest shard so far. Ties resolve by
 * name and by shard index, so the same input always gives the same shards.
 *
 * @param {string[]} files
 * @param {Record<string, number>} weights seconds per file
 * @param {number} count number of shards
 * @returns {string[][]} one sorted file list per shard
 */
export function partition(files, weights, count) {
  if (!Number.isInteger(count) || count < 1) {
    throw new Error(`shard count must be a positive integer, got ${count}`)
  }
  const fallback = median(Object.values(weights))
  const weightOf = (file) => weights[file] ?? fallback
  const unique = [...new Set(files)].sort()
  const order = [...unique].sort((a, b) => weightOf(b) - weightOf(a) || a.localeCompare(b))

  const shards = Array.from({ length: count }, () => ({ files: [], load: 0 }))
  for (const file of order) {
    let lightest = shards[0]
    for (const shard of shards) {
      if (shard.load < lightest.load) lightest = shard
    }
    lightest.files.push(file)
    lightest.load += weightOf(file)
  }
  return shards.map((shard) => shard.files.sort())
}

/** @param {string} value "N/M" */
export function parseShard(value) {
  const match = /^(\d+)\/(\d+)$/.exec(value ?? '')
  if (!match) throw new Error(`expected a shard like 2/5, got '${value}'`)
  const index = Number(match[1])
  const count = Number(match[2])
  if (count < 1 || index < 1 || index > count) {
    throw new Error(`shard ${value} is out of range`)
  }
  return { index, count }
}

function collectFiles(suites, into) {
  for (const suite of suites ?? []) {
    if (suite.file && (suite.specs?.length || suite.suites?.length)) into.add(suite.file)
    collectFiles(suite.suites, into)
  }
}

function listFiles(playwrightArgs) {
  const result = spawnSync(
    'npx',
    ['playwright', 'test', `--config=${CONFIG}`, ...playwrightArgs, '--list', '--reporter=json'],
    { cwd: FRONTEND, encoding: 'utf8', maxBuffer: 256 * 1024 * 1024 }
  )
  if (result.status !== 0) {
    process.stderr.write(result.stderr || result.stdout || '')
    throw new Error(`playwright --list failed with exit code ${result.status}`)
  }
  const report = JSON.parse(result.stdout.slice(result.stdout.indexOf('{')))
  const files = new Set()
  collectFiles(report.suites, files)
  return [...files]
}

function sumDurations(suites, into) {
  for (const suite of suites ?? []) {
    for (const spec of suite.specs ?? []) {
      for (const test of spec.tests ?? []) {
        for (const run of test.results ?? []) {
          into.set(spec.file, (into.get(spec.file) ?? 0) + (run.duration ?? 0))
        }
      }
    }
    sumDurations(suite.suites, into)
  }
}

/**
 * One list of totals per file: a file runs in one shard, so the reports of a
 * single CI run give one value each, and the reports of several runs give one
 * value per run. The median keeps one slow run from skewing a weight.
 *
 * @param {Array<{suites?: object[]}>} reports Playwright JSON reports
 * @returns {Record<string, number>} whole seconds per file, sorted by name
 */
export function weightsFromReports(reports) {
  const totals = new Map()
  for (const report of reports) {
    const durations = new Map()
    sumDurations(report.suites, durations)
    for (const [file, duration] of durations) {
      totals.set(file, [...(totals.get(file) ?? []), duration])
    }
  }
  const weights = {}
  for (const file of [...totals.keys()].sort()) {
    weights[file] = Math.max(1, Math.round(median(totals.get(file)) / 1000))
  }
  return weights
}

function writeWeights(reportPaths) {
  const weights = weightsFromReports(
    reportPaths.map((path) => JSON.parse(readFileSync(path, 'utf8')))
  )
  const count = Object.keys(weights).length
  if (count === 0) throw new Error('the reports contain no test results')
  writeFileSync(WEIGHTS_FILE, `${JSON.stringify(weights, null, 2)}\n`)
  process.stderr.write(`wrote ${count} weights to ${relative(FRONTEND, WEIGHTS_FILE)}\n`)
}

function main(argv) {
  if (argv[0] === '--weights') {
    writeWeights(argv.slice(1))
    return
  }
  const { index, count } = parseShard(argv[0])
  const separator = argv.indexOf('--')
  const playwrightArgs = separator === -1 ? [] : argv.slice(separator + 1)

  const weights = JSON.parse(readFileSync(WEIGHTS_FILE, 'utf8'))
  const files = listFiles(playwrightArgs)
  const mine = partition(files, weights, count)[index - 1]
  if (mine.length === 0) {
    throw new Error(`shard ${index}/${count} is empty: ${files.length} files for ${count} shards`)
  }
  process.stderr.write(`shard ${index}/${count}: ${mine.length} of ${files.length} spec files\n`)
  // A path from the frontend directory: the leading directories keep
  // `chat.spec.ts` from also selecting `admin-chat.spec.ts`.
  process.stdout.write(
    `${mine.map((file) => relative(FRONTEND, join(TEST_DIR, file))).join('\n')}\n`
  )
}

if (import.meta.url === pathToFileURL(process.argv[1] ?? '').href) {
  try {
    main(process.argv.slice(2))
  } catch (error) {
    process.stderr.write(`e2e-shard-files: ${error.message}\n`)
    process.exit(1)
  }
}
