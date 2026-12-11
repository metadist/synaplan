/**
 * The two size numbers of the frontend sources: lines per file and lines per
 * function, the frontend twin of the backend's `SourceMetrics`. `.ts` files
 * and the `<script>` blocks of `.vue` files (split with `@vue/compiler-sfc`)
 * are read with the TypeScript compiler API. A function counts from its first
 * to its last line; it is keyed by its enclosing functions, an anonymous one
 * by the property or call it is passed to, and a repeat gets `#2`, `#3`.
 *
 * Lines are lines of code. A line that holds only a comment is left out, in
 * the file and in a function (`commentLines.ts` finds them), so a note never
 * counts against a size limit. A blank line counts, and so does a line with
 * code and a comment.
 *
 * `sizeRatchet.spec.ts` reads the numbers. `sourceNotes.ts` reads the same
 * functions through `readSource` to check their notes.
 */
import { readdirSync, readFileSync } from 'node:fs'
import { join, relative, sep } from 'node:path'
import { parse as parseSfc, type SFCDescriptor } from '@vue/compiler-sfc'
import ts from 'typescript'
import { commentOnlyLines, type ScriptText } from './commentLines'

export const MAX_FILE_LINES = 800
export const MAX_FUNCTION_LINES = 100

const SOURCE_EXTENSIONS = ['.ts', '.vue']
const EXCLUDED_DIRECTORIES = ['src/generated']
const ANONYMOUS = '<anonymous>'

export interface SourceMetrics {
  lines: number
  /** "outer.inner" => lines */
  functionLines: Record<string, number>
}

/** A script of a source file: the whole `.ts` file, or one `<script>` block of a component. */
export interface ScriptBlock extends ScriptText {
  /** the line of the file (from 0) the block's text starts on */
  startLine: number
  /** true for `<script setup>` */
  setup: boolean
}

/** A function with a body, as the size ratchet and the notes check see it. */
export interface SourceFunction {
  /** "outer.inner" */
  name: string
  /** lines of code from its first to its last line */
  lines: number
  /** the lines of the file (from 0) it starts and ends on */
  firstLine: number
  lastLine: number
  node: ts.FunctionLikeDeclaration
  block: ScriptBlock
}

/** A source file read once: its scripts, its functions, and which of its lines hold only a comment. */
export interface SourceText {
  /** lines of code in the file */
  lines: number
  /** the text of every line of the file, from 0 */
  text: string[]
  /** the numbers of the lines (from 0) that hold only a comment */
  commentOnly: Set<number>
  /** in file order */
  blocks: ScriptBlock[]
  /** in source order, an outer function before the ones inside it */
  functions: SourceFunction[]
}

export interface SizeOffenders {
  scanned: number
  /** "src/path/File.vue" => lines */
  fileLines: Record<string, number>
  /** "src/path/File.vue::outer.inner" => lines */
  functionLines: Record<string, number>
}

export function lineCount(code: string): number {
  if (code === '') {
    return 0
  }
  return code.split('\n').length - (code.endsWith('\n') ? 1 : 0)
}

/** Parses a `.ts` or `.vue` file and measures it. `fileName` decides which of the two it is. */
export function readSource(code: string, fileName: string): SourceText {
  const component = fileName.endsWith('.vue')
    ? parseSfc(code, { filename: fileName, templateParseOptions: { comments: true } }).descriptor
    : undefined
  const blocks = (
    component === undefined ? [{ content: code, offset: 0, setup: false }] : scriptBlocks(component)
  ).map(({ content, offset, setup }): ScriptBlock => ({
    source: ts.createSourceFile(fileName, content, ts.ScriptTarget.Latest, true, ts.ScriptKind.TS),
    offset,
    startLine: code.slice(0, offset).split('\n').length - 1,
    setup,
  }))
  const commentOnly = commentOnlyLines(code, blocks, component)

  const functions: SourceFunction[] = []
  const taken = new Set<string>()
  for (const block of blocks) {
    collectFunctions(block.source, block, [], commentOnly, functions, taken)
  }
  return {
    lines: lineCount(code) - commentOnly.size,
    text: code.split('\n'),
    commentOnly,
    blocks,
    functions,
  }
}

export function measureSource(code: string, fileName: string): SourceMetrics {
  const source = readSource(code, fileName)
  return {
    lines: source.lines,
    functionLines: Object.fromEntries(source.functions.map(({ name, lines }) => [name, lines])),
  }
}

export function scanOffenders(frontendRoot: string): SizeOffenders {
  const offenders: SizeOffenders = { scanned: 0, fileLines: {}, functionLines: {} }
  for (const path of sourceFiles(join(frontendRoot, 'src'))) {
    const file = relative(frontendRoot, path).split(sep).join('/')
    const metrics = measureSource(readFileSync(path, 'utf8'), file)
    offenders.scanned++
    if (metrics.lines > MAX_FILE_LINES) {
      offenders.fileLines[file] = metrics.lines
    }
    for (const [name, lines] of Object.entries(metrics.functionLines)) {
      if (lines > MAX_FUNCTION_LINES) {
        offenders.functionLines[`${file}::${name}`] = lines
      }
    }
  }
  return offenders
}

function scriptBlocks(
  component: SFCDescriptor
): { content: string; offset: number; setup: boolean }[] {
  return [component.script, component.scriptSetup]
    .filter((block) => block !== null)
    .sort((left, right) => left.loc.start.offset - right.loc.start.offset)
    .map((block) => ({
      content: block.content,
      offset: block.loc.start.offset,
      setup: block === component.scriptSetup,
    }))
}

/** Every `.ts` and `.vue` file under `directory`, the generated sources left out. */
export function* sourceFiles(directory: string): Generator<string> {
  for (const entry of readdirSync(directory, { withFileTypes: true })) {
    const path = join(directory, entry.name)
    if (entry.isDirectory()) {
      if (!EXCLUDED_DIRECTORIES.some((excluded) => path.split(sep).join('/').endsWith(excluded))) {
        yield* sourceFiles(path)
      }
    } else if (SOURCE_EXTENSIONS.some((extension) => entry.name.endsWith(extension))) {
      yield path
    }
  }
}

function collectFunctions(
  node: ts.Node,
  block: ScriptBlock,
  scope: string[],
  commentOnly: Set<number>,
  out: SourceFunction[],
  taken: Set<string>
): void {
  ts.forEachChild(node, (child) => {
    if (!isMeasured(child)) {
      collectFunctions(child, block, scope, commentOnly, out, taken)
      return
    }
    const segment = uniqueSegment(scope, functionName(child), taken)
    const firstLine = lineOf(block, child.getStart(block.source))
    const lastLine = lineOf(block, child.getEnd())
    let lines = 0
    for (let line = firstLine; line <= lastLine; line++) {
      lines += commentOnly.has(line) ? 0 : 1
    }
    out.push({
      name: [...scope, segment].join('.'),
      lines,
      firstLine,
      lastLine,
      node: child,
      block,
    })
    collectFunctions(child, block, [...scope, segment], commentOnly, out, taken)
  })
}

/** The line of the file (from 0) that holds `position` of a script block. */
export function lineOf(block: ScriptBlock, position: number): number {
  return block.startLine + block.source.getLineAndCharacterOfPosition(position).line
}

function isMeasured(node: ts.Node): node is ts.FunctionLikeDeclaration {
  return (
    (ts.isFunctionDeclaration(node) ||
      ts.isFunctionExpression(node) ||
      ts.isArrowFunction(node) ||
      ts.isMethodDeclaration(node) ||
      ts.isConstructorDeclaration(node) ||
      ts.isGetAccessorDeclaration(node) ||
      ts.isSetAccessorDeclaration(node)) &&
    node.body !== undefined
  )
}

function functionName(node: ts.FunctionLikeDeclaration): string {
  if (ts.isConstructorDeclaration(node)) {
    return 'constructor'
  }
  if (node.name !== undefined) {
    return propertyName(node.name)
  }
  return nameFromContext(node)
}

function nameFromContext(node: ts.Node): string {
  let child: ts.Node = node
  let parent = node.parent
  while (
    ts.isParenthesizedExpression(parent) ||
    ts.isAsExpression(parent) ||
    ts.isSatisfiesExpression(parent)
  ) {
    child = parent
    parent = parent.parent
  }
  if (
    (ts.isVariableDeclaration(parent) || ts.isPropertyDeclaration(parent)) &&
    parent.initializer === child
  ) {
    return propertyName(parent.name)
  }
  if (ts.isPropertyAssignment(parent)) {
    return propertyName(parent.name)
  }
  if (ts.isBinaryExpression(parent) && parent.right === child) {
    return expressionName(parent.left)
  }
  if (
    (ts.isCallExpression(parent) || ts.isNewExpression(parent)) &&
    parent.arguments?.includes(child as ts.Expression)
  ) {
    return assignedName(parent) ?? expressionName(parent.expression)
  }
  if (ts.isExportAssignment(parent)) {
    return 'default'
  }
  return ANONYMOUS
}

/** `const useChatsStore = defineStore('chats', () => …)` names the callback `useChatsStore`. */
function assignedName(call: ts.CallExpression | ts.NewExpression): string | null {
  const holder = call.parent
  if (
    ts.isVariableDeclaration(holder) &&
    holder.initializer === call &&
    ts.isIdentifier(holder.name)
  ) {
    return holder.name.text
  }
  return null
}

function propertyName(name: ts.PropertyName | ts.BindingName): string {
  if (
    ts.isIdentifier(name) ||
    ts.isPrivateIdentifier(name) ||
    ts.isStringLiteral(name) ||
    ts.isNumericLiteral(name)
  ) {
    return name.text
  }
  return ANONYMOUS
}

function expressionName(expression: ts.Expression): string {
  if (ts.isIdentifier(expression)) {
    return expression.text
  }
  if (ts.isPropertyAccessExpression(expression)) {
    return expression.name.text
  }
  if (
    ts.isElementAccessExpression(expression) &&
    ts.isStringLiteral(expression.argumentExpression)
  ) {
    return expression.argumentExpression.text
  }
  return ANONYMOUS
}

function uniqueSegment(scope: string[], name: string, taken: Set<string>): string {
  let segment = name
  for (let repeat = 2; taken.has([...scope, segment].join('.')); repeat++) {
    segment = `${name}#${repeat}`
  }
  taken.add([...scope, segment].join('.'))
  return segment
}
