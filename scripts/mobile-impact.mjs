#!/usr/bin/env node

import { createHash } from 'node:crypto'
import { execFileSync } from 'node:child_process'
import { readFileSync, writeFileSync } from 'node:fs'
import { basename, dirname, isAbsolute, resolve } from 'node:path'
import { fileURLToPath, pathToFileURL } from 'node:url'

import { githubPullRequestReader, resolveReleasePullRequests } from './mobile-release-pulls.mjs'

const SCRIPT_DIR = dirname(fileURLToPath(import.meta.url))
const DEFAULT_ROOT = resolve(SCRIPT_DIR, '..')
const DEFAULT_POLICY_PATH = resolve(DEFAULT_ROOT, '.github/mobile-impact-policy.json')

const escapeRegexCharacter = (character) =>
  /[\\^$+?.()|[\]{}]/.test(character) ? `\\${character}` : character

export const globToRegex = (glob) => {
  let expression = '^'

  for (let index = 0; index < glob.length; index += 1) {
    const character = glob[index]
    if (character !== '*') {
      expression += escapeRegexCharacter(character)
      continue
    }

    if (glob[index + 1] !== '*') {
      expression += '[^/]*'
      continue
    }

    index += 1
    if (glob[index + 1] === '/') {
      expression += '(?:.*/)?'
      index += 1
    } else {
      expression += '.*'
    }
  }

  return new RegExp(`${expression}$`)
}

const matchesAny = (path, patterns) =>
  patterns.some((pattern) => globToRegex(pattern).test(path))

const compareText = (left, right) => left < right ? -1 : left > right ? 1 : 0

const normalizedEntry = (entry) => {
  const path = entry.path.replaceAll('\\', '/').replace(/^\.\//, '')
  const status = (entry.status || 'M').slice(0, 1).toUpperCase()

  if (!path || isAbsolute(path) || path.split('/').includes('..')) {
    return { path, status, invalid: true }
  }

  return { path, status, ...(entry.previousPath ? { previousPath: entry.previousPath } : {}) }
}

export const loadPolicy = (policyPath = DEFAULT_POLICY_PATH) =>
  JSON.parse(readFileSync(policyPath, 'utf8'))

// `approvedPaths` and `approveAll` only lift the files that the policy lists
// under `otaApprovalRequired`. They never reach a store-required path or the
// fail-closed fallback, so an approval cannot widen what ships over the air
// beyond the one category that is decided by a person.
export const classifyFiles = (
  entries,
  policy = loadPolicy(),
  { approvedPaths = [], approveAll = false } = {}
) => {
  const approved = new Set(approvedPaths)
  const approvalPatterns = policy.otaApprovalRequired?.patterns ?? []
  // Files a name pattern catches although they hold none of the guarded
  // behavior. Exact paths only: a glob here would open the category again.
  const approvalExcluded = policy.otaApprovalRequired?.excludedPatterns ?? []

  if (entries.length === 0) {
    return {
      classification: 'no-app-impact',
      reasons: [
        {
          classification: 'no-app-impact',
          reason: 'No changed files were supplied.',
          files: []
        }
      ],
      files: []
    }
  }

  const rank = new Map(policy.classifications.map((classification, index) => [classification, index]))
  // `key` is the path an approval is recorded under: the entry's own path,
  // also when the previous name of a renamed file is the one being judged.
  const classifyPath = (path, key) => {
    if (matchesAny(path, policy.storeRequired.patterns)) {
      return { classification: 'store-required', reason: policy.storeRequired.reason }
    }
    if (matchesAny(path, approvalPatterns) && !approvalExcluded.includes(path)) {
      const approval = approveAll || approved.has(key) ? 'approved' : 'required'
      return approval === 'approved'
        ? { classification: 'ota-candidate', reason: policy.otaApprovalRequired.approvedReason, approval }
        : { classification: 'store-required', reason: policy.otaApprovalRequired.reason, approval }
    }
    if (matchesAny(path, policy.otaCandidate.patterns)) {
      // An excluded path is reported with its own reason rather than the generic
      // fallback, so the manifest says why an asset-looking file is held back.
      return matchesAny(path, policy.otaCandidate.excludedPatterns ?? [])
        ? {
            classification: policy.fallback.classification,
            reason: policy.otaCandidate.excludedReason ?? policy.fallback.reason
          }
        : { classification: 'ota-candidate', reason: policy.otaCandidate.reason }
    }
    if (
      matchesAny(path, policy.backendOnly.patterns) &&
      !matchesAny(path, policy.backendOnly.excludedPatterns)
    ) {
      return { classification: 'backend-only', reason: policy.backendOnly.reason }
    }
    if (matchesAny(path, policy.noAppImpact.patterns)) {
      return { classification: 'no-app-impact', reason: policy.noAppImpact.reason }
    }
    return { classification: policy.fallback.classification, reason: policy.fallback.reason }
  }

  const files = entries.map(normalizedEntry).map((entry) => {
    if (entry.invalid) {
      return { ...entry, classification: policy.fallback.classification, reason: policy.fallback.reason }
    }

    let verdict = classifyPath(entry.path, entry.path)
    // A rename is judged by both names. Judged by the new one alone, moving a
    // file out of a store-required or approval-required name would release it.
    if (entry.status === 'R' && entry.previousPath) {
      const previous = normalizedEntry({ path: entry.previousPath })
      const before = previous.invalid
        ? { classification: policy.fallback.classification, reason: policy.fallback.reason }
        : classifyPath(previous.path, entry.path)
      const pending = (candidate) => candidate.approval === 'required'
      if (
        rank.get(before.classification) > rank.get(verdict.classification) ||
        (rank.get(before.classification) === rank.get(verdict.classification) && pending(before) && !pending(verdict))
      ) {
        verdict = before
      } else if (before.approval && !verdict.approval) {
        // Keeps the approval visible on a file that left a guarded name.
        verdict = { ...verdict, approval: before.approval }
      }
    }

    return { ...entry, ...verdict }
  }).sort((left, right) => compareText(left.path, right.path) || compareText(left.status, right.status))

  const classification = files.reduce(
    (highest, file) => rank.get(file.classification) > rank.get(highest)
      ? file.classification
      : highest,
    policy.classifications[0]
  )

  const reasonsByKey = new Map()
  for (const file of files) {
    const key = `${file.classification}\0${file.reason}`
    const existing = reasonsByKey.get(key) ?? {
      classification: file.classification,
      reason: file.reason,
      files: []
    }
    existing.files.push(file.path)
    reasonsByKey.set(key, existing)
  }

  return {
    classification,
    reasons: [...reasonsByKey.values()].sort((left, right) =>
      rank.get(right.classification) - rank.get(left.classification) ||
      compareText(left.reason, right.reason)
    ),
    files: files.map(({ reason: _reason, invalid: _invalid, ...file }) => file)
  }
}

export const escalateWithLabels = (classification, labels, policy = loadPolicy()) => {
  const rank = new Map(policy.classifications.map((value, index) => [value, index]))
  const labelToClassification = new Map(
    policy.classifications.map((value) => [policy.labels[value], value])
  )

  return labels.reduce((highest, label) => {
    const candidate = labelToClassification.get(label)
    if (!candidate || rank.get(candidate) <= rank.get(highest)) {
      return highest
    }
    return candidate
  }, classification)
}

export const createManifest = ({
  repository,
  baseSha,
  headSha,
  tag = null,
  apiContractHash = null,
  createdAt,
  entries,
  labels = [],
  approvedPaths = [],
  approveAll = false,
  policy = loadPolicy()
}) => {
  const result = classifyFiles(entries, policy, { approvedPaths, approveAll })
  const classification = escalateWithLabels(result.classification, labels, policy)
  const reasons = [...result.reasons]

  if (classification !== result.classification) {
    reasons.unshift({
      classification,
      reason: 'An existing mobile-impact label escalated the calculated classification.',
      files: []
    })
  }

  return {
    schemaVersion: policy.schemaVersion,
    repository,
    baseSha,
    headSha,
    tag,
    apiContractHash,
    classification,
    reasons,
    files: result.files,
    createdAt: new Date(createdAt).toISOString()
  }
}

export const serializeManifest = (manifest) => `${JSON.stringify(manifest, null, 2)}\n`

export const checksumManifest = (serializedManifest) =>
  createHash('sha256').update(serializedManifest).digest('hex')

export const parseExplicitFiles = (content) =>
  content.split(/\r?\n/).filter(Boolean).map((line) => {
    const fields = line.split('\t')
    if (/^[A-Z][0-9]*$/.test(fields[0]) && fields.length >= 2) {
      return fields[0].startsWith('R') || fields[0].startsWith('C')
        ? { status: fields[0], previousPath: fields[1], path: fields[2] }
        : { status: fields[0], path: fields[1] }
    }

    const colonMatch = line.match(/^([AMDR]):(.+)$/)
    return colonMatch
      ? { status: colonMatch[1], path: colonMatch[2] }
      : { status: 'M', path: line }
  })

const git = (root, args) =>
  execFileSync('git', args, { cwd: root, encoding: 'utf8' }).trim()

export const parseGitDiff = (output) => {
  const fields = output.split('\0')
  const entries = []

  for (let index = 0; index < fields.length && fields[index]; index += 1) {
    const status = fields[index]
    const path = fields[index + 1]
    index += 1

    if (status.startsWith('R') || status.startsWith('C')) {
      const newPath = fields[index + 1]
      index += 1
      entries.push({ status, path: newPath, previousPath: path })
    } else {
      entries.push({ status, path })
    }
  }

  return entries
}

const parseArguments = (arguments_) => {
  const options = { root: DEFAULT_ROOT, labels: [], files: [], approvedPaths: [] }
  const flagOptions = new Set(['--help', '--ota-approved-all', '--release-pull-requests'])
  const valueOptions = new Set([
    '--root', '--policy', '--base', '--head', '--output', '--repository',
    '--created-at', '--files', '--file', '--label', '--tag', '--api-contract',
    '--ota-approved'
  ])

  for (let index = 0; index < arguments_.length; index += 1) {
    const option = arguments_[index]
    if (flagOptions.has(option)) {
      options[option.slice(2).replaceAll('-', '_')] = true
      continue
    }
    if (!valueOptions.has(option) || arguments_[index + 1] === undefined) {
      throw new Error(`Unknown or incomplete option: ${option}`)
    }

    const value = arguments_[index + 1]
    index += 1
    if (option === '--file') options.files.push(...parseExplicitFiles(value))
    else if (option === '--files') options.files_file = value
    else if (option === '--label') options.labels.push(value)
    else if (option === '--ota-approved') options.approvedPaths.push(value)
    else options[option.slice(2).replaceAll('-', '_')] = value
  }

  return options
}

const repositoryName = (root) => {
  try {
    const remote = git(root, ['remote', 'get-url', 'origin'])
    const match = remote.match(/[:/]([^/:]+\/[^/]+?)(?:\.git)?$/)
    return match ? match[1] : basename(root)
  } catch {
    return basename(root)
  }
}

const usage = `Usage:
  node scripts/mobile-impact.mjs --base <git-ref> [--head <git-ref>] [options]
  node scripts/mobile-impact.mjs --files <name-status-file> [--file A:path] [options]

Options:
  --root <path>          Repository root
  --policy <path>        JSON policy path
  --base <git-ref>       Base revision for git diff
  --head <git-ref>       Head revision (default: HEAD)
  --files <path>         Explicit newline or git name-status file list
  --file <status:path>   Explicit changed file; may be repeated
  --label <label>        Existing label; may be repeated
  --ota-approved <path>  Approval-required path approved for the air; may be repeated
  --ota-approved-all     Approve every approval-required path (one labeled pull request)
  --release-pull-requests
                         Read the labels of every pull request merged between
                         base and head from GitHub (needs gh and GH_TOKEN): an
                         escalation label on any of them applies to the release,
                         and an approval-required path is approved when every
                         pull request that changed it carries the approval label
  --output <path>        Manifest path (default: mobile-release-manifest.json)
  --repository <name>    Repository identifier override
  --tag <tag>            Coordinated source release tag
  --api-contract <path>  OpenAPI document to hash into the manifest
  --created-at <date>    UTC timestamp override
`

export const runCli = (arguments_) => {
  const options = parseArguments(arguments_)
  if (options.help) {
    process.stdout.write(usage)
    return
  }

  const root = resolve(options.root)
  const policy = loadPolicy(options.policy ? resolve(options.policy) : resolve(root, '.github/mobile-impact-policy.json'))
  const headRef = options.head ?? 'HEAD'
  const headSha = git(root, ['rev-parse', headRef])
  const explicitEntries = options.files
  const hasExplicitInput = explicitEntries.length > 0 || Boolean(options.files_file)
  if (options.files_file) {
    explicitEntries.push(...parseExplicitFiles(readFileSync(resolve(options.files_file), 'utf8')))
  }

  if (!hasExplicitInput && !options.base) {
    throw new Error('--base is required when no explicit file list is supplied.')
  }

  const baseRef = options.base ?? headRef
  const baseSha = git(root, ['rev-parse', baseRef])
  const entries = hasExplicitInput
    ? explicitEntries
    : parseGitDiff(execFileSync(
      'git',
      ['diff', '--name-status', '-z', '--find-renames', baseRef, headRef],
      { cwd: root, encoding: 'utf8' }
    ))
  const createdAt = options.created_at ?? git(root, ['show', '-s', '--format=%cI', headSha])
  const apiContractHash = options.api_contract
    ? checksumManifest(readFileSync(resolve(root, options.api_contract)))
    : null
  const repository = options.repository ?? repositoryName(root)
  const labels = [...options.labels]
  const approvedPaths = [...options.approvedPaths]

  if (options.release_pull_requests) {
    if (hasExplicitInput) {
      throw new Error('--release-pull-requests needs a git range (--base), not an explicit file list.')
    }
    const pending = classifyFiles(entries, policy, { approvedPaths })
      .files.filter((file) => file.approval === 'required')
    const range = `${baseSha}..${headSha}`
    const commitsOf = (args) => git(root, ['rev-list', range, ...args]).split('\n').filter(Boolean)
    const resolved = resolveReleasePullRequests({
      commits: commitsOf([]),
      // A renamed file is approved by the pull requests that changed either name.
      pathCommits: new Map(pending.map((file) => [
        file.path,
        commitsOf(['--', file.path, ...(file.previousPath ? [file.previousPath] : [])])
      ])),
      readPullRequests: githubPullRequestReader(repository),
      policy
    })
    labels.push(...resolved.labels)
    approvedPaths.push(...resolved.approvedPaths)
    // Names the pull requests that still need the label for the path to ship
    // over the air; the manifest itself only records the outcome.
    for (const { path, blockers } of resolved.unapproved) {
      process.stderr.write(`Not approved for over-the-air delivery: ${path} (${blockers.join('; ')})\n`)
    }
  }

  const manifest = createManifest({
    repository,
    baseSha,
    headSha,
    tag: options.tag ?? null,
    apiContractHash,
    createdAt,
    entries,
    labels,
    approvedPaths,
    approveAll: Boolean(options.ota_approved_all),
    policy
  })
  const serialized = serializeManifest(manifest)
  const outputPath = resolve(root, options.output ?? 'mobile-release-manifest.json')

  writeFileSync(outputPath, serialized)
  process.stdout.write(`sha256:${checksumManifest(serialized)}\n`)
}

if (process.argv[1] && pathToFileURL(resolve(process.argv[1])).href === import.meta.url) {
  try {
    runCli(process.argv.slice(2))
  } catch (error) {
    process.stderr.write(`${error.message}\n`)
    process.exitCode = 1
  }
}
