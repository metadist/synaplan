#!/usr/bin/env node

// Decides how much of the local gate a change needs, from the paths it
// touches. `make ci-local` and `make test-e2e-scope` ask this script; nobody
// decides by feel.
//
//   node scripts/local-gate-scope.mjs            # this checkout against origin/main
//   node scripts/local-gate-scope.mjs --base <ref>
//   node scripts/local-gate-scope.mjs --files-from <file|->
//
// It prints `key=value` lines: backend, frontend, e2e, e2e_grep, reason.
//
// The local gate is the early filter. `All Checks Passed` on the pull request
// still runs everything, so a narrower local run can cost a CI round but
// cannot let a failure through to main.
//
// Why a side can be left out: the backend container mounts `backend/` and
// `plugins/`, the frontend container mounts `frontend/` and `plugins/`.
// PHPUnit, PHPStan and deptrac cannot read a frontend file, Vitest and
// vue-tsc cannot read a backend file. A change on one side therefore cannot
// change the other side's result, with one exception: the OpenAPI annotations
// in the backend are the source of the generated Zod schemas the frontend
// compiles against. A backend file that carries them counts for both sides.
//
// Everything fails closed: an empty or unreadable diff, and any path that is
// not listed below, runs both sides and the full Playwright suite.

import { execFileSync } from 'node:child_process'
import { existsSync, readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { pathToFileURL } from 'node:url'

/**
 * Paths no unit or static check of either side reads, and that do not change
 * how the app behaves in a browser. The root tests (`tests/*.test.mjs`) cover
 * the workflows, compose files and scripts, and the gate always runs them.
 */
const NEITHER_SIDE = [
  /^docs\//,
  /^_devextras\//,
  /^sidecars\//,
  /^deploy\//,
  /^cloudflare\//,
  /^\.github\//,
  /^\.vscode\//,
  /^tests\//,
  /^[^/]+\.md$/,
  /^LICENSE$/,
]

/** Unit tests and their fixtures: one side's gate, never a browser run. */
const UNIT_TEST_ONLY = [/^backend\/tests\//, /^frontend\/tests\/unit\//]

const E2E_SPEC = /^frontend\/tests\/e2e\/tests\/(.+\.spec\.ts)$/

/**
 * Frontend source whose reach is the screens that render it. Anything else
 * under `frontend/` (router, stores, services, composables, styles, the entry
 * files, the E2E helpers and config) can break any journey.
 */
const FRONTEND_LEAF = [
  /^frontend\/src\/components\//,
  /^frontend\/src\/views\//,
  /^frontend\/src\/i18n\/locales\//,
]

const matches = (patterns, path) => patterns.some((pattern) => pattern.test(path))

const normalize = (files) => [
  ...new Set(
    (files ?? [])
      .map((file) => String(file).trim().replace(/^\.\//, ''))
      .filter(Boolean)
  ),
]

/** Backend paths that shape the OpenAPI document whatever their content. */
const OPENAPI_CONFIG = /^backend\/config\/packages\/nelmio_api_doc\./

const OPENAPI_IMPORT = 'OpenApi\\'

/**
 * True for a backend source file that imports the OpenAPI attributes, now or
 * in the version the change started from: taking the last attribute out of a
 * file changes the document as much as adding one. A file that is gone
 * (deleted or renamed away) may have carried them, so it counts.
 *
 * @param {string} path
 * @param {string} root
 * @param {(path: string) => string} before content at the merge base, '' for a new file
 */
export const carriesOpenApi = (path, root = process.cwd(), before = () => '') => {
  if (!/^backend\/src\/.+\.php$/.test(path)) return false
  const file = resolve(root, path)
  if (!existsSync(file)) return true
  return readFileSync(file, 'utf8').includes(OPENAPI_IMPORT) || before(path).includes(OPENAPI_IMPORT)
}

/**
 * Which side a path belongs to: 'none', 'backend', 'frontend' or 'both'.
 *
 * @param {string} path
 * @param {(path: string) => boolean} touchesOpenApi
 */
export const sideOf = (path, touchesOpenApi = () => false) => {
  if (matches(NEITHER_SIDE, path)) return 'none'
  if (path.startsWith('backend/')) {
    return OPENAPI_CONFIG.test(path) || touchesOpenApi(path) ? 'both' : 'backend'
  }
  if (path.startsWith('frontend/')) return 'frontend'
  return 'both'
}

const ALL = 'both sides and the full Playwright suite'

/**
 * @param {string[]} files changed paths, relative to the repository root
 * @param {{ touchesOpenApi?: (path: string) => boolean }} options
 * @returns {{ backend: boolean, frontend: boolean, e2e: 'none'|'specs'|'targeted'|'full', e2eSpecs: string[], reason: string }}
 */
export const classifyLocalGate = (files, { touchesOpenApi = () => false } = {}) => {
  const paths = normalize(files)
  if (paths.length === 0) {
    return {
      backend: true,
      frontend: true,
      e2e: 'full',
      e2eSpecs: [],
      reason: `no changed paths found; running ${ALL}`,
    }
  }

  const side = (path) => sideOf(path, touchesOpenApi)
  const sides = paths.map(side)
  const backend = sides.some((side) => side === 'backend' || side === 'both')
  const frontend = sides.some((side) => side === 'frontend' || side === 'both')

  const e2eSpecs = paths.map((path) => E2E_SPEC.exec(path)?.[1]).filter(Boolean)
  const behaviour = paths.filter(
    (path) => side(path) !== 'none' && !matches(UNIT_TEST_ONLY, path) && !E2E_SPEC.test(path)
  )

  let e2e = 'full'
  if (behaviour.length === 0) {
    e2e = e2eSpecs.length > 0 ? 'specs' : 'none'
  } else if (behaviour.every((path) => matches(FRONTEND_LEAF, path))) {
    e2e = 'targeted'
  }

  const ran = [backend && 'backend', frontend && 'frontend'].filter(Boolean)
  const shared = paths.find((path) => side(path) === 'both')
  const why = shared
    ? `${shared} counts for both sides`
    : `${paths.length} changed path${paths.length === 1 ? '' : 's'}`
  return {
    backend,
    frontend,
    e2e,
    e2eSpecs: [...new Set(e2eSpecs)].sort(),
    reason: `${why}; unit and static: ${ran.join(' + ') || 'root tests only'}; Playwright: ${e2e}`,
  }
}

/** Tag of the tests every targeted Playwright run includes. */
export const SMOKE_TAG = '@smoke'

/**
 * The `--grep` value for a narrowed Playwright run, or '' when the run is the
 * full suite or no run at all. Playwright matches it against the file name
 * and the titles, so one expression selects the smoke tests and whole files.
 *
 * @param {{ e2e: string, e2eSpecs: string[] }} scope
 * @param {string[]} extraSpecs spec file names the author adds for the journey they changed
 */
export const e2eGrep = (scope, extraSpecs = []) => {
  const specs = [...new Set([...scope.e2eSpecs, ...normalize(extraSpecs)])].sort()
  for (const spec of specs) {
    if (!/^[A-Za-z0-9_./-]+\.spec\.ts$/.test(spec)) {
      throw new Error(`not a spec file name: '${spec}'`)
    }
  }
  if (scope.e2e === 'specs') return specs.join('|')
  if (scope.e2e === 'targeted') return [SMOKE_TAG, ...specs].join('|')
  return ''
}

const git = (args, cwd = process.cwd()) =>
  execFileSync('git', args, { cwd, encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] })

const mergeBaseOf = (base, cwd) => git(['merge-base', base, 'HEAD'], cwd).trim()

/** Committed, staged, unstaged and untracked paths against the merge base. */
export const changedFiles = (base = 'origin/main') => {
  try {
    const mergeBase = mergeBaseOf(base)
    if (!mergeBase) return []
    return normalize([
      ...git(['diff', '--name-only', '--no-renames', mergeBase]).split('\n'),
      ...git(['ls-files', '--others', '--exclude-standard']).split('\n'),
    ])
  } catch {
    return []
  }
}

/** Reads a path as it was at the merge base; '' when it did not exist there. */
export const contentBefore = (base = 'origin/main', root = process.cwd()) => {
  let mergeBase = ''
  try {
    mergeBase = mergeBaseOf(base, root)
  } catch {
    mergeBase = ''
  }
  return (path) => {
    if (!mergeBase) return ''
    try {
      return git(['show', `${mergeBase}:${path}`], root)
    } catch {
      return ''
    }
  }
}

const readOption = (arguments_, name) => {
  const index = arguments_.indexOf(name)
  return index >= 0 ? arguments_[index + 1] : undefined
}

export const runCli = (arguments_ = [], env = process.env) => {
  const from = readOption(arguments_, '--files-from')
  const base = readOption(arguments_, '--base')
  const files =
    from === undefined
      ? changedFiles(base)
      : readFileSync(from === '-' ? 0 : from, 'utf8').split(/\r?\n/)
  const before = contentBefore(base)
  const scope = classifyLocalGate(files, {
    touchesOpenApi: (path) => carriesOpenApi(path, process.cwd(), before),
  })
  const extra = String(env.E2E_SPECS ?? '').split(/[\s,]+/)
  return [
    `backend=${scope.backend}`,
    `frontend=${scope.frontend}`,
    `e2e=${scope.e2e}`,
    `e2e_grep=${e2eGrep(scope, extra)}`,
    `reason=${scope.reason}`,
    '',
  ].join('\n')
}

if (process.argv[1] && pathToFileURL(resolve(process.argv[1])).href === import.meta.url) {
  try {
    process.stdout.write(runCli(process.argv.slice(2)))
  } catch (error) {
    process.stderr.write(`local-gate-scope: ${error.message}\n`)
    process.exitCode = 1
  }
}
