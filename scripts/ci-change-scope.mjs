#!/usr/bin/env node

// Decides how much of CI a run actually needs.
//
// Four modes, fail-closed to `heavy` whenever the diff is empty, unreadable
// or contains anything outside the deployment catalog or the documentation:
//
//   thin     — only catalog pins changed. Lint the templates, skip the image
//              and E2E path. Used for the bot's "install X in new deployments"
//              pull request and the merge that follows it.
//   docs     — a pull request that changes only documentation: `docs/`, a
//              Markdown file in the repository root, or `LICENSE`. None of
//              them is copied into an image or read by a backend, frontend
//              or E2E job, so those are skipped. The guards, lint, Semgrep,
//              the template checks and the root tooling tests still run.
//              The push to main that follows the merge stays `heavy`: it
//              publishes the `ci-<sha>` images a release tag promotes.
//   promote  — a plain release tag whose commit already published
//              `ci-<sha>-amd64` / `ci-<sha>-arm64` from main. Retag those
//              images; do not rebuild or retest the same tree.
//   heavy    — everything else. Full tests, and on main/tags the publish path.
//
// Sidecar jobs (compute, transcriber, voice) are not part of "full tests".
// Each runs only when the diff touches that sidecar, or when the diff is
// unknown, or when this file or ci.yml changed. A rename counts both the
// new path and the previous path. A file list that hits the GitHub cap
// (3,000 on a pull request, 300 on a compare) is treated as unknown.
// A thin or promote run skips
// them: those trees were already tested. A docs run names no sidecar path. The Go suite itself is not reduced.
// A sidecar this diff asked for must succeed. A skip is accepted only when
// it was not asked for. The socket guard stays in the lint job, because it
// scans every file.
//
// The pin path list is the catalog reader plus the Umbrel package prefix the
// rollout guard already allows, so a sixth pin file cannot be forgotten here
// without also being forgotten there.

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { pathToFileURL } from 'node:url'

import { CATALOG_PATHS } from './read-release-version.mjs'

const PLAIN_RELEASE_TAG_REF = /^refs\/tags\/v\d+\.\d+\.\d+$/
const UNKNOWN_CHANGE = '__unknown__'

/** GitHub stops listing files past these counts, with no truncation flag. */
export const GITHUB_DIFF_ENTRY_CAP = {
  pull_request: 3000,
  push: 300,
}

/**
 * True when a file list is long enough that later paths may be missing.
 * An event with no known cap fails closed.
 */
export const diffListTruncated = (eventName, entryCount) => {
  const cap = GITHUB_DIFF_ENTRY_CAP[eventName]
  if (cap == null) {
    return true
  }

  return Number(entryCount) >= cap
}

/**
 * Turn the workflow's F/P listing into paths. The listing arrives on stdin,
 * never as a process argument: a pull request near the 3,000 cap is larger
 * than the command-line limit. A capped list becomes the unknown marker.
 */
export const decodeListedDiff = (eventName, text) => {
  const lines = String(text ?? '')
    .split('\n')
    .map((line) => line.trimEnd())
    .filter(Boolean)
  const entries = lines.filter((line) => line.startsWith('F\t')).length
  if (diffListTruncated(eventName, entries)) {
    return { truncated: true, entries, paths: [UNKNOWN_CHANGE] }
  }

  return {
    truncated: false,
    entries,
    paths: lines
      .filter((line) => line.startsWith('F\t') || line.startsWith('P\t'))
      .map((line) => line.slice(2))
      .filter(Boolean),
  }
}

export const PIN_PATH_PREFIXES = ['deploy/umbrel/synaplan/', 'deploy/casaos/Synaplan/']

export const isPinPath = (path) => {
  const normalized = String(path ?? '').replace(/^\.\//, '')
  if (normalized === '' || normalized === UNKNOWN_CHANGE) {
    return false
  }
  if (CATALOG_PATHS.includes(normalized)) {
    return true
  }
  return PIN_PATH_PREFIXES.some((prefix) => normalized.startsWith(prefix))
}

/**
 * Paths that exercise one sidecar's own CI job. A prefix matches a directory.
 * The socket guard is not here: it scans every file, so the lint job
 * runs it on every pull request.
 */
export const SIDECAR_PATHS = {
  compute: ['sidecars/synaplan-compute/'],
  // The watchdog is built in a stage of the backend image, and its job reads
  // the Go release from that stage. A heavy run tests it whatever changed
  // (see sidecarsForChange); these paths say what belongs to it.
  watchdog: ['sidecars/synaplan-watchdog/', '_docker/backend/Dockerfile'],
  egress: ['sidecars/synaplan-egress/'],
  transcriber: ['sidecars/synaplan-transcriber/'],
  voice: ['sidecars/synaplan-voice/'],
}

/** Changing the rule itself, or a script the sidecar jobs run, retests every sidecar. */
const SIDECAR_RULE_PATHS = [
  '.github/workflows/ci.yml',
  'scripts/ci-change-scope.mjs',
  'scripts/dockerfile-go-version.sh',
  'scripts/go-advisory-gate.mjs',
  'scripts/npm-audit-gate.sh',
]

const normalizeFiles = (files) =>
  [...new Set((files ?? []).map((file) => String(file).trim()).filter(Boolean))]

const matchesSidecar = (path, prefixes) =>
  prefixes.some((prefix) => (prefix.endsWith('/') ? path.startsWith(prefix) : path === prefix))

/**
 * Which sidecar jobs this diff needs. Fail closed: an empty or unreadable
 * diff, a release tag that must rebuild, or a change to the CI rule tests
 * every sidecar. Thin and promote skip them.
 *
 * The watchdog is the exception among them: its binary ships inside the
 * backend image, and every heavy run builds that image and, on main and on a
 * tag, publishes it. So a heavy run always builds, tests and checks the
 * watchdog for advisories, also when the diff touches none of its files. An
 * advisory that came out since its last change would otherwise ship unseen.
 *
 * @returns {{ compute: boolean, watchdog: boolean, egress: boolean, transcriber: boolean, voice: boolean }}
 */
export const sidecarsForChange = ({ eventName, ref, files = [], mode }) => {
  const none = { compute: false, watchdog: false, egress: false, transcriber: false, voice: false }
  const all = { compute: true, watchdog: true, egress: true, transcriber: true, voice: true }
  if (mode === 'thin' || mode === 'promote') {
    return none
  }
  if (eventName === 'push' && String(ref ?? '').startsWith('refs/tags/')) {
    return all
  }

  const paths = normalizeFiles(files)
  if (paths.length === 0 || paths.includes(UNKNOWN_CHANGE)) {
    return all
  }
  if (paths.some((path) => SIDECAR_RULE_PATHS.includes(path))) {
    return all
  }

  return {
    compute: paths.some((path) => matchesSidecar(path, SIDECAR_PATHS.compute)),
    watchdog:
      mode === 'heavy' || paths.some((path) => matchesSidecar(path, SIDECAR_PATHS.watchdog)),
    egress: paths.some((path) => matchesSidecar(path, SIDECAR_PATHS.egress)),
    transcriber: paths.some((path) => matchesSidecar(path, SIDECAR_PATHS.transcriber)),
    voice: paths.some((path) => matchesSidecar(path, SIDECAR_PATHS.voice)),
  }
}

/**
 * A sidecar this diff asked for must succeed. A skipped job is acceptable
 * only when it was not asked for. Cancelled and failed never are.
 */
export const sidecarResultOk = (needed, result) => {
  const required = needed === true || needed === 'true'
  if (required) {
    return result === 'success'
  }

  return result === 'success' || result === 'skipped'
}

/** A directory whose files are documentation only. */
export const DOCS_PATH_PREFIXES = ['docs/']

/** Root files without the `.md` suffix that are documentation only. */
export const DOCS_ROOT_FILES = ['LICENSE']

/**
 * True for a path no test job reads: anything under `docs/`, a Markdown
 * file in the repository root, or `LICENSE`. Markdown below another
 * directory is not listed, because a README next to code can be read by it
 * (deployment guides, prompt files, fixtures).
 */
export const isDocsPath = (path) => {
  const normalized = String(path ?? '').replace(/^\.\//, '')
  if (normalized === '' || normalized === UNKNOWN_CHANGE || normalized.includes('..')) {
    return false
  }
  if (DOCS_PATH_PREFIXES.some((prefix) => normalized.startsWith(prefix))) {
    return true
  }
  if (normalized.includes('/')) {
    return false
  }

  return DOCS_ROOT_FILES.includes(normalized) || normalized.endsWith('.md')
}

/** Every listed path, a rename's previous name included, is documentation. */
export const isDocsOnlyChange = (files) => {
  const paths = normalizeFiles(files)
  return paths.length > 0 && paths.every((path) => isDocsPath(path))
}

export const isPinOnlyChange = (files) => {
  const paths = [...new Set((files ?? []).map((file) => String(file).trim()).filter(Boolean))]
  return paths.length > 0 && paths.every((path) => isPinPath(path))
}

export const classifyCiChangeScope = ({ eventName, ref, files = [], canPromote = false }) => {
  const refName = String(ref ?? '')
  if (eventName === 'push' && PLAIN_RELEASE_TAG_REF.test(refName)) {
    if (canPromote) {
      return {
        mode: 'promote',
        reason: 'plain release tag with a green main CI run and published ci-<sha> images',
      }
    }
    return {
      mode: 'heavy',
      reason: 'plain release tag without a reusable main image; building and testing here',
    }
  }

  if (eventName === 'push' && refName.startsWith('refs/tags/')) {
    return {
      mode: 'heavy',
      reason: 'non-plain tag; full publish path',
    }
  }

  if (isPinOnlyChange(files)) {
    return {
      mode: 'thin',
      reason: 'only deployment catalog pins changed',
    }
  }

  if (eventName === 'pull_request' && isDocsOnlyChange(files)) {
    return {
      mode: 'docs',
      reason: 'only documentation changed in this pull request',
    }
  }

  return {
    mode: 'heavy',
    reason: 'application or unlisted paths changed',
  }
}

const readOption = (arguments_, name) => {
  const index = arguments_.indexOf(name)
  return index >= 0 ? arguments_[index + 1] : undefined
}

const readFiles = (arguments_) => {
  const fromPath = readOption(arguments_, '--files-from')
  if (fromPath === undefined) {
    return []
  }
  const source = fromPath === '-' ? 0 : fromPath
  return readFileSync(source, 'utf8')
    .split(/\r?\n/)
    .map((line) => line.trim())
    .filter(Boolean)
}

export const runCli = (arguments_ = []) => {
  const eventName = readOption(arguments_, '--event')
  const ref = readOption(arguments_, '--ref')
  const files = readFiles(arguments_)
  const result = classifyCiChangeScope({
    eventName,
    ref,
    files,
    canPromote: readOption(arguments_, '--can-promote') === 'true',
  })
  const sidecars = sidecarsForChange({ eventName, ref, files, mode: result.mode })
  return [
    `mode=${result.mode}`,
    `reason=${result.reason}`,
    `compute=${sidecars.compute}`,
    `watchdog=${sidecars.watchdog}`,
    `egress=${sidecars.egress}`,
    `transcriber=${sidecars.transcriber}`,
    `voice=${sidecars.voice}`,
    '',
  ].join('\n')
}

if (process.argv[1] && pathToFileURL(resolve(process.argv[1])).href === import.meta.url) {
  try {
    process.stdout.write(runCli(process.argv.slice(2)))
  } catch (error) {
    process.stderr.write(`${error.message}\n`)
    process.exitCode = 1
  }
}
