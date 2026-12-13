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
// - a `.php`, `.ts` or `.vue` file, in blank lines and comment lines only;
//   in a `.php` file the text before the opening tag `<?php` is output, so
//   any change there is a change of code
// - the two notes ledgers, which may lose entries
// - nothing else: any other file that differs is a problem
//
// A comment line is decided line by line, and strictly, so code cannot pass
// as one: see `codeLines`. A line inside a string of several lines is text
// of the string, so the strings are followed too: a PHP heredoc, a quoted
// PHP string, and a template literal or a continued quoted string in
// TypeScript (see `stringScanner`). Where the scanner cannot tell what it
// read, every later line of that script counts as code, so the answer is
// "not notes only" rather than a guess.
//
// What it cannot see: a `/` after a name, a number, a closing bracket or a
// string is read as a division, unless a keyword such as `return` stands
// right before it on the same line; anywhere else it starts a regular
// expression. So a regular expression after `if (…)`, or at the start of a
// line below `return`, is read as a division. And a `<!--` line inside a
// quoted attribute value of several lines in the markup of a `.vue` file
// counts as a comment. The pull request still runs the full CI.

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
 * its line, a `[open, close]` pair runs over lines. A `.ts` file is script
 * from top to bottom, a `.php` file from its opening tag on, and a `.vue`
 * file is markup with a script and a style part in it.
 */
const SYNTAX = {
  script: { line: '//', blocks: [['/*', '*/']] },
  style: { line: null, blocks: [['/*', '*/']] },
  markup: { line: null, blocks: [['<!--', '-->']] },
}

/** The tags that open the script and the style part of a `.vue` file. */
const PART_TAGS = { script: /^<script\b/, style: /^<style\b/ }

/** The tag that starts PHP code in a `.php` file: `<?php` or `<?=`. Before it, PHP prints the text. */
const PHP_OPEN = /<\?(?:php\b|=)/

/** A PHP heredoc or nowdoc opens at the end of a line: `<<<TEXT`, `<<<'TEXT'`, `<<<"TEXT"`. */
const HEREDOC = /<<<[ \t]*(['"]?)([A-Za-z_][A-Za-z0-9_]*)\1$/

const USAGE = 'usage: node scripts/notes-only-diff.mjs BASE'
const MAX_QUOTED = 80

/**
 * Whether `line` ends the script or style part of a `.vue` file. The part
 * ends at its closing tag wherever that stands, inside a comment or a string
 * too: the component compiler reads it as raw text.
 */
const closesPart = (part, line) => part !== 'markup' && line.includes(`</${part}`)

/** The part of the markup of a `.vue` file that `line` opens, or null. */
const partOpenedBy = (line) =>
  Object.keys(PART_TAGS).find((tag) => PART_TAGS[tag].test(line) && !line.includes(`</${tag}>`)) ??
  null

/**
 * The index of the `>` that ends the tag `line` opens, or -1 when the tag
 * runs on. A `>` inside a quoted attribute value, such as
 * `generic="T extends Array<string>"`, does not end it.
 */
const openingTagEnd = (line) => {
  let quote = null
  for (let index = 0; index < line.length; index++) {
    const char = line[index]
    if (quote !== null) {
      quote = char === quote ? null : quote
    } else if (char === '"' || char === "'") {
      quote = char
    } else if (char === '>') {
      return index
    }
  }
  return -1
}

/** Words after which a `/` starts a regular expression, not a division. */
const KEYWORD_BEFORE_REGEX =
  /(?:^|[^\w$])(?:return|typeof|instanceof|in|of|new|delete|void|throw|case|do|else|yield|await)$/

/** The index after the regular expression that starts at `start`, or -1 when the line ends first. */
const regexEnd = (text, start) => {
  let inClass = false
  for (let index = start + 1; index < text.length; index++) {
    const char = text[index]
    if (char === '\\') {
      index++
    } else if (char === '[') {
      inClass = true
    } else if (char === ']') {
      inClass = false
    } else if (char === '/' && !inClass) {
      return index + 1
    }
  }
  return -1
}

/**
 * Follows the strings of one script from line to line, so that a line inside
 * a string of several lines reads as text of the string. `php` picks the
 * language: in PHP a quoted string may run over lines and `#` starts a
 * comment (`#[` an attribute); in TypeScript a template literal runs over
 * lines (with code in its `${}`), a quoted string only after a `\` at the
 * end of its line, and a `/` may start a regular expression.
 *
 * `holdsText()` says whether the next line starts inside a string. It also
 * says yes for good once the scanner lost track: after a TypeScript quote or
 * regular expression still open at the end of its line, and after a PHP
 * closing tag `?>` outside a string, which ends PHP and starts output.
 */
const stringScanner = (php) => {
  const frames = [{ kind: 'code', depth: 0 }]
  let inComment = false
  let lost = false
  let previous = ''

  /** Whether a `/` after `before` on its line starts a regular expression. */
  const startsRegex = (before) => {
    const lead = before.trimEnd()
    const last = lead === '' ? previous : lead.at(-1)
    if (/[\w$]/.test(last)) {
      return KEYWORD_BEFORE_REGEX.test(lead)
    }
    return !(lead.endsWith('++') || lead.endsWith('--') || /[)\]}'"`]/.test(last))
  }

  /** Reads one character at code level and returns the index to go on from. */
  const readCode = (text, index, frame) => {
    const char = text[index]
    if (text.startsWith('//', index) || (php && char === '#' && text[index + 1] !== '[')) {
      // The rest of the line is a comment; in PHP a `?>` ends it.
      lost = php && text.includes('?>', index)
      return text.length
    }
    if (text.startsWith('/*', index)) {
      inComment = true
      return index + 2
    }
    if (php && text.startsWith('?>', index)) {
      lost = true
      return text.length
    }
    if (char === "'" || char === '"' || (php && char === '`')) {
      frames.push({ kind: 'quote', quote: char })
    } else if (char === '`') {
      frames.push({ kind: 'template' })
    } else if (!php && char === '/' && startsRegex(text.slice(0, index))) {
      const end = regexEnd(text, index)
      lost = end === -1
      previous = ')'
      return end === -1 ? text.length : end
    } else if (char === '{') {
      frame.depth++
    } else if (char === '}' && frame.depth === 0 && frames.length > 1) {
      frames.pop()
    } else if (char === '}') {
      frame.depth--
    }
    if (!/\s/.test(char)) {
      previous = char
    }
    return index + 1
  }

  /** Reads one character inside a string and returns the index to go on from. */
  const readString = (text, index, frame) => {
    const char = text[index]
    if (char === '\\') {
      return index + 2
    }
    if (char === (frame.kind === 'template' ? '`' : frame.quote)) {
      frames.pop()
      previous = char
    } else if (frame.kind === 'template' && text.startsWith('${', index)) {
      frames.push({ kind: 'code', depth: 0 })
      return index + 2
    }
    return index + 1
  }

  const read = (raw) => {
    const text = raw.endsWith('\r') ? raw.slice(0, -1) : raw
    let index = 0
    while (index < text.length && !lost) {
      const frame = frames.at(-1)
      if (inComment) {
        const close = text.indexOf('*/', index)
        inComment = close === -1
        index = close === -1 ? text.length : close + 2
      } else {
        index =
          frame.kind === 'code' ? readCode(text, index, frame) : readString(text, index, frame)
      }
    }
    // A TypeScript quote runs on only after a `\` at the very end of its line.
    const frame = frames.at(-1)
    if (!php && frame.kind === 'quote' && !(text.endsWith('\\') && index > text.length)) {
      lost = true
    }
  }

  return { read, holdsText: () => lost || frames.at(-1).kind !== 'code' }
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
 * - a line whose first characters are `//`; in a `.php` file not when it
 *   holds `?>`, which ends the comment and starts output
 * - a line inside a block that a line starting with `/*` or `<!--` opened.
 *   An opener in the middle of a line opens nothing.
 * - the line that closes such a block, unless text follows the closer
 *
 * So a line that starts with `*` is a comment only inside a block. In a
 * `.vue` file `<!--` counts in the markup, `//` and `/*` in the script, and
 * `/*` in the style; in a `.php` and a `.ts` file `<!--` opens nothing. A
 * line that starts inside a string of several lines is code, a blank one
 * too: it is text of the string. That is every line of a PHP heredoc, and
 * every line `stringScanner` finds inside a string. In a `.php` file every
 * line up to the one with the opening tag `<?php` or `<?=` is code, because
 * PHP prints it. In a `.vue` file the script starts right after its opening
 * tag, on the same line.
 */
export const codeLines = (text, path) => {
  const component = path.endsWith('.vue')
  const php = path.endsWith('.php')
  const code = []
  let part = component ? 'markup' : 'script'
  let strings = component ? null : stringScanner(php)
  let closer = null
  let heredoc = null
  // PHP prints every line before its opening tag, a blank one too.
  let output = php

  // Walk the file once, top to bottom: the open block, the open heredoc, the
  // open string and the part of a component carry over from line to line.
  text.split('\n').forEach((raw, index) => {
    const line = raw.trim()
    const push = () => code.push({ number: index + 1, text: raw })
    const keep = () => {
      push()
      heredoc = php ? heredocOpenedBy(line) : null
    }

    if (output) {
      push()
      const open = PHP_OPEN.exec(raw)
      if (open !== null) {
        output = false
        strings.read(raw.slice(open.index + open[0].length))
      }
      return
    }
    if (heredoc !== null) {
      push()
      if (closesHeredoc(line, heredoc)) {
        heredoc = null
        strings.read(raw)
      }
      return
    }
    if (component && closesPart(part, line)) {
      part = 'markup'
      strings = null
      closer = null
      push()
      return
    }
    const inString = strings?.holdsText() ?? false
    strings?.read(raw)
    if (inString) {
      push()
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

    const opened = component && part === 'markup' ? partOpenedBy(line) : null
    if (opened !== null) {
      part = opened
      strings = opened === 'script' ? stringScanner(false) : null
      // Script may start on the line of its opening tag, a string too.
      const tagEnd = openingTagEnd(raw)
      if (strings !== null && tagEnd !== -1) {
        strings.read(raw.slice(tagEnd + 1))
      }
      push()
      return
    }

    const syntax = SYNTAX[part]
    if (syntax.line !== null && line.startsWith(syntax.line) && !(php && line.includes('?>'))) {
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
