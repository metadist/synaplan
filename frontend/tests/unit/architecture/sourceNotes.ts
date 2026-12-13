/**
 * The notes a frontend source file is missing, by the rule in
 * `docs/CODE_NOTES.md`, the frontend twin of the backend's `SourceNotes`:
 *
 * 1. a `.ts` module starts with an intro, a component has it first thing
 *    inside `<script setup>`
 * 2. a function of 30 lines or more has a note above it
 * 3. a function of 30 lines or more has a block note inside
 *
 * Reads the functions and their sizes through `readSource` of
 * `sourceMetrics.ts`, so "30 lines" is the number the size ratchet measures:
 * lines of code from the first to the last line of the function.
 * `codeNotes.spec.ts` keeps the ledger of the files this finds. It can tell
 * that a note is there, not that it is true.
 */
import { readFileSync } from 'node:fs'
import { join, relative, sep } from 'node:path'
import ts from 'typescript'
import {
  lineOf,
  readSource,
  sourceFiles,
  type ScriptBlock,
  type SourceFunction,
  type SourceText,
} from './sourceMetrics'

export const LONG_FUNCTION_LINES = 30

/** A test and a type declaration carry no notes; `src/generated` is left out by `sourceFiles`. */
const UNCHECKED_FILES = ['.spec.ts', '.d.ts']

/** The start of a comment line that is a tag, a tool instruction or a reminder, not a sentence about the code. */
const NOT_A_NOTE =
  /^(@|eslint-|prettier-|istanbul\b|v8 ignore|c8 ignore|noinspection\b|todo\b|fixme\b|<reference\b|#(end)?region\b)/i

export interface MissingNotes {
  scanned: number
  /** "src/path/File.vue" => one sentence per missing note */
  files: Record<string, string[]>
}

/**
 * What `code` is missing, one sentence per missing note with its line: the
 * intro first, then the functions from top to bottom. Empty when the file
 * meets the rule. `fileName` decides between a module and a component.
 */
export function missingNotes(code: string, fileName: string): string[] {
  const source = readSource(code, fileName)
  const missing: string[] = []

  // Rule 1: a doc comment before the first line of code of the module, or
  // of the `<script setup>` of a component; its plain `<script>` does not count.
  const home = fileName.endsWith('.vue')
    ? source.blocks.find((block) => block.setup)
    : source.blocks.at(0)
  if (home === undefined) {
    missing.push('line 1: no <script setup> to hold the intro')
  } else if (!hasIntro(home)) {
    const where = fileName.endsWith('.vue') ? 'first thing inside <script setup>' : 'at the top'
    missing.push(`line ${home.startLine + 1}: no intro ${where}`)
  }

  // Rules 2 and 3: a comment above each long function, and a `//` line of
  // its own inside it.
  for (const fn of source.functions.filter(({ lines }) => lines >= LONG_FUNCTION_LINES)) {
    const about = `line ${fn.firstLine + 1}: ${fn.name}() has ${fn.lines} lines and`
    if (!saysSomething(commentAbove(source, fn))) {
      missing.push(`${about} no note above it`)
    }
    if (!hasBlockNote(source, fn)) {
      missing.push(`${about} no block note inside`)
    }
  }
  return missing
}

/** Every `.ts` and `.vue` file under `src/` that misses a note, with what it misses. */
export function scanMissingNotes(frontendRoot: string): MissingNotes {
  const found: MissingNotes = { scanned: 0, files: {} }
  for (const path of sourceFiles(join(frontendRoot, 'src'))) {
    if (UNCHECKED_FILES.some((ending) => path.endsWith(ending))) {
      continue
    }
    const file = relative(frontendRoot, path).split(sep).join('/')
    const missing = missingNotes(readFileSync(path, 'utf8'), file)
    found.scanned++
    if (missing.length > 0) {
      found.files[file] = missing
    }
  }
  return found
}

/**
 * Whether a comment says something about the code: at least one of its
 * lines holds words and is not a tag (`@param`), a tool instruction
 * (`eslint-disable`) or a reminder (`TODO`).
 */
export function saysSomething(comment: string): boolean {
  return comment.split('\n').some((line) => {
    const text = line.replace(/^[\s/*]+|[\s/*]+$/g, '')
    return !NOT_A_NOTE.test(text) && /\p{L}/u.test(text)
  })
}

/**
 * Whether a doc comment that says something stands before the first line of
 * code of the script. The comments are read by the TypeScript scanner, so a
 * `/**` written inside a `//` line is no doc comment.
 */
function hasIntro(block: ScriptBlock): boolean {
  const { text } = block.source
  return (ts.getLeadingCommentRanges(text, 0) ?? []).some(
    ({ kind, pos, end }) =>
      kind === ts.SyntaxKind.MultiLineCommentTrivia &&
      text.startsWith('/**', pos) &&
      !text.startsWith('/**/', pos) &&
      saysSomething(text.slice(pos, end))
  )
}

/**
 * The comment directly above the line a function is held on: the lines that
 * hold only a comment, up to the first line that does not.
 */
function commentAbove(source: SourceText, fn: SourceFunction): string {
  const holder = holderOf(fn.node)
  const lines: string[] = []
  for (
    let line = lineOf(fn.block, holder.getStart(fn.block.source)) - 1;
    source.commentOnly.has(line);
    line--
  ) {
    lines.unshift(source.text[line])
  }
  return lines.join('\n')
}

/**
 * What a function is written into, which is where its note goes: the function
 * itself when it is declared, else the statement or the property that holds
 * it. `const total = computed(() => …)` is noted above `const`, a callback
 * passed to `watch(…)` above the call.
 */
function holderOf(fn: ts.Node): ts.Node {
  let node = fn
  while (
    !ts.isSourceFile(node.parent) &&
    !ts.isBlock(node.parent) &&
    !ts.isModuleBlock(node.parent) &&
    !ts.isCaseOrDefaultClause(node.parent) &&
    !ts.isClassElement(node) &&
    !ts.isObjectLiteralElementLike(node)
  ) {
    node = node.parent
  }
  return node
}

/** Whether a `//` line of its own that says something stands between the first and the last line of a function. */
function hasBlockNote(source: SourceText, fn: SourceFunction): boolean {
  for (let line = fn.firstLine + 1; line < fn.lastLine; line++) {
    const text = source.text[line].trim()
    if (source.commentOnly.has(line) && text.startsWith('//') && saysSomething(text)) {
      return true
    }
  }
  return false
}
