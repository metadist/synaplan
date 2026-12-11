/**
 * Which lines of a frontend source file hold only a comment. The size ratchet
 * leaves these lines out and the notes check looks for its notes on them
 * (`sourceMetrics.ts` calls this, `sourceNotes.ts` reads the result).
 *
 * Decided by the parsers, not by the look of a line, so a `//` inside a
 * template literal stays code. TypeScript is read by its tokens, the template
 * of a component by the comment nodes of `@vue/compiler-sfc`, a style block
 * and the space between the blocks by a scan for comment marks.
 */
import type { SFCDescriptor } from '@vue/compiler-sfc'
import ts from 'typescript'

/** A script as TypeScript, with the place its text starts at in the file. */
export interface ScriptText {
  source: ts.SourceFile
  /** 0 for a `.ts` file, the start of the block's content for a component */
  offset: number
}

/** `[from, to)` in characters of the file */
type Range = [number, number]

/** `NodeTypes.COMMENT` of `@vue/compiler-core`, which the SFC compiler does not export. */
const TEMPLATE_COMMENT = 3

/**
 * The numbers of the lines (from 0) that hold a comment and nothing else.
 * `component` is the parsed file when it is a `.vue` file; a `.ts` file has
 * one script that starts at 0.
 */
export function commentOnlyLines(
  code: string,
  scripts: ScriptText[],
  component?: SFCDescriptor
): Set<number> {
  // One flag per character: 1 where it belongs to code. A component starts
  // as all code, a script as none, and each parser then corrects its part.
  const isCode = new Uint8Array(code.length).fill(component === undefined ? 0 : 1)
  for (const script of scripts) {
    isCode.fill(0, script.offset, script.offset + script.source.text.length)
    markTokens(script.source, script.source, (from, to) => {
      isCode.fill(1, script.offset + from, script.offset + to)
    })
  }
  for (const [from, to] of component === undefined ? [] : markupComments(code, component)) {
    isCode.fill(0, from, to)
  }

  return linesWithoutCode(code, isCode)
}

/** Calls `mark` with the range of every token under `node`. A JSDoc comment is no token. */
function markTokens(
  node: ts.Node,
  source: ts.SourceFile,
  mark: (from: number, to: number) => void
): void {
  const children = node.getChildren(source)
  if (children.length === 0) {
    mark(node.getStart(source), node.getEnd())
    return
  }
  for (const child of children) {
    if (!ts.isJSDoc(child)) {
      markTokens(child, source, mark)
    }
  }
}

/** The comments of a component outside its scripts: in the template, in the styles, and between the blocks. */
function markupComments(code: string, component: SFCDescriptor): Range[] {
  const ranges: Range[] = []
  collectTemplateComments(component.template?.ast?.children ?? [], ranges)
  for (const style of component.styles) {
    const start = style.loc.start.offset
    ranges.push(
      ...styleComments(style.content).map(([from, to]): Range => [start + from, start + to])
    )
  }

  // Between the blocks an SFC holds nothing but white space and comments.
  const blocks = [
    component.template,
    component.script,
    component.scriptSetup,
    ...component.styles,
    ...component.customBlocks,
  ].filter((block) => block !== null)
  for (const match of code.matchAll(/<!--[\s\S]*?-->/g)) {
    const inside = blocks.some(
      (block) => match.index >= block.loc.start.offset && match.index < block.loc.end.offset
    )
    if (!inside) {
      ranges.push([match.index, match.index + match[0].length])
    }
  }
  return ranges
}

/** Walks the parsed template for its comment nodes. Only an element has child nodes at this stage. */
function collectTemplateComments(nodes: readonly unknown[], ranges: Range[]): void {
  for (const node of nodes) {
    if (typeof node !== 'object' || node === null) {
      continue
    }
    const { type, loc, children } = node as {
      type?: number
      loc?: { start: { offset: number }; end: { offset: number } }
      children?: unknown
    }
    if (type === TEMPLATE_COMMENT && loc !== undefined) {
      ranges.push([loc.start.offset, loc.end.offset])
    }
    if (Array.isArray(children)) {
      collectTemplateComments(children, ranges)
    }
  }
}

/** The comments of a style block. A comment mark inside a quoted string is text. */
function styleComments(css: string): Range[] {
  const ranges: Range[] = []
  let quote = ''
  for (let index = 0; index < css.length; index++) {
    const char = css[index]
    if (quote !== '') {
      if (char === '\\') {
        index++
      } else if (char === quote) {
        quote = ''
      }
    } else if (char === '"' || char === "'") {
      quote = char
    } else if (char === '/' && css[index + 1] === '*') {
      const close = css.indexOf('*/', index + 2)
      const end = close === -1 ? css.length : close + 2
      ranges.push([index, end])
      index = end - 1
    }
  }
  return ranges
}

/** The lines that hold text, none of it code. */
function linesWithoutCode(code: string, isCode: Uint8Array): Set<number> {
  const lines = new Set<number>()
  let line = 0
  let hasText = false
  let hasCode = false
  for (let index = 0; index <= code.length; index++) {
    if (index === code.length || code[index] === '\n') {
      if (hasText && !hasCode) {
        lines.add(line)
      }
      line++
      hasText = false
      hasCode = false
    } else if (!isWhiteSpace(code.charCodeAt(index))) {
      hasText = true
      hasCode = hasCode || isCode[index] === 1
    }
  }
  return lines
}

/** Space, tab, the line controls, no-break space and the byte order mark. */
function isWhiteSpace(charCode: number): boolean {
  return (
    charCode === 32 || (charCode >= 9 && charCode <= 13) || charCode === 160 || charCode === 0xfeff
  )
}
