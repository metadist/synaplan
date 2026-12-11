#!/usr/bin/env node

// Answers one question about this checkout: does it differ from BASE in
// anything but notes?
//
//   node scripts/notes-only-diff.mjs origin/main
//
// A pull request that only adds notes (docs/CODE_NOTES.md) must change no
// code. Run this before its push and paste the first line it prints into the
// pull request body. It prints `notes only: …` and exits 0, or it prints
// `not notes only: …`, one line per problem, and exits 1. Exit 2 means it
// could not compare at all.
//
// It compares the merge base of BASE and HEAD with the working tree, files
// git does not track yet included, so nothing is left out that a commit could
// still pick up. Three things may differ:
//
// - a `.php`, `.ts` or `.vue` file, in blank lines and comment lines only
// - the two notes ledgers, which may lose entries
// - nothing else: any other file that differs is a problem
//
// A comment line is decided line by line, and strictly, so code cannot pass
// as one: see `codeLines`. What these rules cannot see is a line inside a
// string of several lines. A PHP heredoc is followed for that reason; a
// template literal and a quoted PHP string of several lines are not. The pull
// request still runs the full CI.

import { execFileSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { pathToFileURL } from 'node:url'

/**
 * The notes ledgers, written by `CodeNotesTest` in the backend and by
 * `codeNotes.spec.ts` in the frontend. Paths from the repository root.
 */
export const LEDGERS = [
  'backend/tests/Architecture/codeNotesBaseline.json',
  'frontend/tests/unit/architecture/codeNotesBaseline.json',
]

/** The files that carry notes. Any other file cannot be judged line by line. */
const NOTED = /\.(php|ts|vue)$/

/**
 * What starts a comment in each part of a file. `line` runs to the end of
 * its line, a `[open, close]` pair runs over lines. A `.php` and a `.ts` file
 * are script from top to bottom, a `.vue` file is markup with a script and a
 * style part in it.
 */
const SYNTAX = {
  script: { line: '//', blocks: [['/*', '*/']] },
  style: { line: null, blocks: [['/*', '*/']] },
  markup: { line: null, blocks: [['<!--', '-->']] },
}

/** The tags that open the script and the style part of a `.vue` file. */
const PART_TAGS = { script: /^<script\b/, style: /^<style\b/ }

/** A PHP heredoc or nowdoc opens at the end of a line: `<<<TEXT`, `<<<'TEXT'`, `<<<"TEXT"`. */
const HEREDOC = /<<<[ \t]*(['"]?)([A-Za-z_][A-Za-z0-9_]*)\1$/

const USAGE = 'usage: node scripts/notes-only-diff.mjs BASE'
const MAX_QUOTED = 80

/** The part of a `.vue` file the lines after `line` belong to. */
const partAfter = (part, line) => {
  if (part !== 'markup') {
    return line.startsWith(`</${part}>`) ? 'markup' : part
  }
  const opened = Object.keys(PART_TAGS).find(
    (tag) => PART_TAGS[tag].test(line) && !line.includes(`</${tag}>`)
  )
  return opened ?? part
}

/** The name of the heredoc that `line` opens, or null when it opens none. */
const heredocOpenedBy = (line) => HEREDOC.exec(line)?.[2] ?? null

/** Whether `line` closes the heredoc `name`: it starts with the name, and not with a longer one. */
const closesHeredoc = (line, name) =>
  line.startsWith(name) && !/^[A-Za-z0-9_]/.test(line.slice(name.length))

/**
 * The lines of a file that are code: neither blank nor a comment line, each
 * with its number (from 1) and its exact text.
 *
 * A comment line is one of these, and nothing else:
 * - a line whose first characters are `//`
 * - a line inside a block that a line starting with `/*` or `<!--` opened.
 *   An opener in the middle of a line opens nothing.
 * - the line that closes such a block, unless text follows the closer
 *
 * So a line that starts with `*` is a comment only inside a block. In a
 * `.vue` file `<!--` counts in the markup, `//` and `/*` in the script, and
 * `/*` in the style; in a `.php` and a `.ts` file `<!--` opens nothing. In a
 * `.php` file every line of a heredoc is code, a blank one too: it is text
 * of the string.
 */
export const codeLines = (text, path) => {
  const component = path.endsWith('.vue')
  const php = path.endsWith('.php')
  const code = []
  let part = component ? 'markup' : 'script'
  let closer = null
  let heredoc = null

  // Walk the file once, top to bottom: the open block, the open heredoc and
  // the part of a component carry over from line to line.
  text.split('\n').forEach((raw, index) => {
    const line = raw.trim()
    const keep = () => {
      code.push({ number: index + 1, text: raw })
      heredoc = php ? heredocOpenedBy(line) : null
    }

    if (heredoc !== null) {
      code.push({ number: index + 1, text: raw })
      if (closesHeredoc(line, heredoc)) {
        heredoc = null
      }
      return
    }
    if (closer !== null) {
      const end = line.indexOf(closer)
      if (end === -1) {
        return
      }
      const rest = line.slice(end + closer.length).trim()
      closer = null
      if (rest !== '') {
        keep()
      }
      return
    }
    if (line === '') {
      return
    }

    if (component && partAfter(part, line) !== part) {
      part = partAfter(part, line)
      keep()
      return
    }

    const syntax = SYNTAX[part]
    if (syntax.line !== null && line.startsWith(syntax.line)) {
      return
    }
    const block = syntax.blocks.find(([open]) => line.startsWith(open))
    if (block === undefined) {
      keep()
      return
    }
    const [open, close] = block
    const end = line.indexOf(close, open.length)
    if (end === -1) {
      closer = close
    } else if (line.slice(end + close.length).trim() !== '') {
      keep()
    }
  })

  return code
}

/**
 * The first code line that differs between two versions of a file, as
 * `{ before, after }`, or null when the code is the same. A side is null
 * where that version has no line left to compare.
 */
export const codeChange = (before, after, path) => {
  const was = codeLines(before, path)
  const is = codeLines(after, path)
  let first = was.findIndex((line, index) => line.text !== is[index]?.text)
  if (first === -1 && is.length > was.length) {
    first = was.length
  }
  return first === -1 ? null : { before: was[first] ?? null, after: is[first] ?? null }
}

/** A ledger file as its list of paths and everything else it holds. */
const readLedger = (text) => {
  let parsed
  try {
    parsed = JSON.parse(text)
  } catch {
    throw new Error('is not valid JSON')
  }
  const { files, ...rest } = parsed ?? {}
  if (!Array.isArray(files) || files.some((file) => typeof file !== 'string')) {
    throw new Error('"files" is not a list of paths')
  }
  return { files, rest }
}

/**
 * How many entries a ledger lost between two versions. Throws with the
 * reason when it changed in any other way: an entry gained, the order of the
 * entries, or another field.
 */
export const ledgerLoss = (before, after) => {
  const was = readLedger(before)
  const is = readLedger(after)

  for (const key of new Set([...Object.keys(was.rest), ...Object.keys(is.rest)])) {
    if (JSON.stringify(was.rest[key]) !== JSON.stringify(is.rest[key])) {
      throw new Error(`"${key}" changed`)
    }
  }
  const listed = new Set(was.files)
  const gained = is.files.filter((file) => !listed.has(file))
  if (gained.length > 0) {
    throw new Error(`gained ${gained.join(', ')}`)
  }
  const left = new Set(is.files)
  if (was.files.filter((file) => left.has(file)).join('\n') !== is.files.join('\n')) {
    throw new Error('the order of its entries changed')
  }
  return was.files.length - is.files.length
}

const quoted = (line) => {
  const text = line.text.trim()
  return `\`${text.length > MAX_QUOTED ? `${text.slice(0, MAX_QUOTED)}…` : text}\``
}

/** One line for a file whose code differs, with the line to look at. */
const describeCodeChange = (path, { before, after }) => {
  if (after === null) {
    return `${path}:${before.number}: code changed: ${quoted(before)} is gone (line of the base)`
  }
  if (before === null) {
    return `${path}:${after.number}: code changed: ${quoted(after)} is new`
  }
  return `${path}:${after.number}: code changed: ${quoted(after)} was ${quoted(before)}`
}

/** What is wrong with one changed ledger, or null; `count` receives the entries it lost. */
const ledgerProblem = ({ path, status, before, after }, count) => {
  if (status === 'A') {
    return `${path}: added`
  }
  try {
    count(status === 'D' ? readLedger(before).files.length : ledgerLoss(before, after))
    return null
  } catch (error) {
    return `${path}: ${error.message}`
  }
}

/** What is wrong with one changed `.php`, `.ts` or `.vue` file, or null. */
const noteProblem = ({ path, status, modeChanged, before, after }) => {
  if (status === 'A' || status === 'D') {
    return `${path}: ${status === 'A' ? 'added' : 'deleted'}`
  }
  if (modeChanged === true) {
    return `${path}: file mode changed`
  }
  const change = codeChange(before, after, path)
  return change === null ? null : describeCodeChange(path, change)
}

/**
 * The verdict on a list of changed files, each `{ path, status, modeChanged,
 * before, after }` with the status letter of `git diff` and both contents
 * (null where the file does not exist). Returns the problems, the number of
 * `.php`, `.ts` and `.vue` files that changed, and the entries the ledgers
 * lost.
 */
export const judge = (changes) => {
  const problems = []
  let files = 0
  let lost = 0

  // One verdict per file: a ledger, a file that carries notes, or a file
  // this script cannot read as notes at all.
  for (const change of changes) {
    let problem
    if (LEDGERS.includes(change.path)) {
      problem = ledgerProblem(change, (entries) => (lost += entries))
    } else if (NOTED.test(change.path)) {
      files++
      problem = noteProblem(change)
    } else {
      problem = `${change.path}: cannot be read as notes (not a .php, .ts or .vue file)`
    }
    if (problem !== null) {
      problems.push(problem)
    }
  }

  return { problems, files, lost }
}

const git = (args, root) =>
  execFileSync('git', args, {
    cwd: root,
    encoding: 'utf8',
    stdio: ['ignore', 'pipe', 'ignore'],
    maxBuffer: 256 * 1024 * 1024,
  })

/**
 * Every file of the working tree under `cwd` that differs from the merge
 * base of `base` and HEAD, in the shape `judge` reads, with the merge base.
 * A rename shows as a deleted and an added file. Throws when git cannot name
 * a merge base.
 */
export const changesAgainst = (base, cwd = process.cwd()) => {
  const root = git(['rev-parse', '--show-toplevel'], cwd).trim()
  const mergeBase = git(['merge-base', base, 'HEAD'], root).trim()
  const judged = (path) => LEDGERS.includes(path) || NOTED.test(path)
  const read = (path) => (judged(path) ? readFileSync(join(root, path), 'utf8') : '')
  const changes = []

  // Tracked files: `--raw -z` prints a record of modes, hashes and status,
  // then the path, each closed by a NUL.
  const fields = git(['diff', '--raw', '--no-renames', '--no-abbrev', '-z', mergeBase], root)
    .split('\0')
    .filter((field) => field !== '')
  for (let index = 0; index + 1 < fields.length; index += 2) {
    const [oldMode, newMode, , , status] = fields[index].slice(1).split(' ')
    const path = fields[index + 1]
    changes.push({
      path,
      status,
      modeChanged: status !== 'A' && status !== 'D' && oldMode !== newMode,
      before: status !== 'A' && judged(path) ? git(['show', `${mergeBase}:${path}`], root) : null,
      after: status === 'D' ? null : read(path),
    })
  }

  // Files git does not track yet would be new files in the next commit.
  const untracked = git(['ls-files', '--others', '--exclude-standard', '-z'], root)
    .split('\0')
    .filter((path) => path !== '')
  for (const path of untracked) {
    changes.push({ path, status: 'A', modeChanged: false, before: null, after: read(path) })
  }

  return { mergeBase, changes }
}

const counted = (count, one, many) => `${count} ${count === 1 ? one : many}`

/** The answer for `node scripts/notes-only-diff.mjs BASE`: exit status and what to print. */
export const runCli = (arguments_ = [], cwd = process.cwd()) => {
  const [base] = arguments_
  if (arguments_.length !== 1 || base.startsWith('-')) {
    return { status: 2, stdout: '', stderr: `${USAGE}\n` }
  }

  let compared
  try {
    compared = changesAgainst(base, cwd)
  } catch (error) {
    const reason = String(error.message).split('\n')[0]
    const stderr = `notes-only-diff: cannot compare this checkout with ${base}: ${reason}\n`
    return { status: 2, stdout: '', stderr }
  }

  const against = compared.mergeBase.slice(0, 12)
  const { problems, files, lost } = judge(compared.changes)
  if (problems.length > 0) {
    const head = `not notes only: ${counted(problems.length, 'problem', 'problems')} against ${against}`
    return { status: 1, stdout: `${[head, ...problems].join('\n')}\n`, stderr: '' }
  }
  if (compared.changes.length === 0) {
    return { status: 0, stdout: `notes only: nothing differs from ${against}\n`, stderr: '' }
  }
  const differ = `${counted(files, 'file differs', 'files differ')} from ${against} in comments and blank lines`
  const shrank = lost > 0 ? `, the ledgers lost ${counted(lost, 'entry', 'entries')}` : ''
  return { status: 0, stdout: `notes only: ${differ}${shrank}\n`, stderr: '' }
}

if (process.argv[1] && pathToFileURL(resolve(process.argv[1])).href === import.meta.url) {
  const result = runCli(process.argv.slice(2))
  process.stdout.write(result.stdout)
  process.stderr.write(result.stderr)
  process.exitCode = result.status
}
