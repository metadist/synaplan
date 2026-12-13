// @vitest-environment node
/**
 * The frontend notes ledger, twin of the backend's `CodeNotesTest`: a `.ts`
 * and a `.vue` file under `src/` carries the notes `docs/CODE_NOTES.md` asks
 * for. An intro at the top of a module or first thing inside `<script setup>`,
 * and for each function of 30 lines or more a note above it and a block note
 * inside. `src/generated`, `*.spec.ts` and `*.d.ts` are not checked.
 *
 * `codeNotesBaseline.json` lists the files that did not meet the rule when it
 * came in. A listed file is exempt as a whole until it leaves the list. A
 * file that is not listed must meet the rule, so a new file always does, and
 * so does a file that was moved or renamed. A listed file that meets the rule
 * fails the stale-entry test, which prints the line to delete.
 *
 * The ledger only shrinks. This drops the entries that are done and never
 * adds one; a missing ledger file is an empty ledger:
 * `docker compose exec -T -e UPDATE_CODE_NOTES=1 frontend npx vitest run tests/unit/architecture/codeNotes.spec.ts`
 */
import { existsSync, readFileSync, writeFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
import { LONG_FUNCTION_LINES, missingNotes, saysSomething, scanMissingNotes } from './sourceNotes'

const FRONTEND_ROOT = fileURLToPath(new URL('../../..', import.meta.url))
const LEDGER = fileURLToPath(new URL('./codeNotesBaseline.json', import.meta.url))
const LEDGER_COMMENT =
  'Frontend code notes ledger (tests/unit/architecture/codeNotes.spec.ts). The files under src/ that miss a note asked for by docs/CODE_NOTES.md. A listed file is exempt until it leaves the list. Entries are only removed, never added: UPDATE_CODE_NOTES=1 drops the ones that are done.'
/** Guard against a vacuous pass if the scan breaks (1,159 files on 2026-12-11). */
const MIN_EXPECTED_FILES = 800

const measured = scanMissingNotes(FRONTEND_ROOT)
if (process.env.UPDATE_CODE_NOTES === '1' && existsSync(LEDGER)) {
  writeLedger(shrunk(readLedger(), Object.keys(measured.files)))
}
const ledger = readLedger()

describe('frontend code notes', () => {
  it('scans the whole source tree', () => {
    expect(measured.scanned).toBeGreaterThan(MIN_EXPECTED_FILES)
  })

  it('finds its notes in every file that is not on the ledger', () => {
    const listed = new Set(ledger)
    const unlisted = Object.entries(measured.files).filter(([file]) => !listed.has(file))

    expect(
      unlisted.map(([file, missing]) => [file, ...missing].join('\n    ')),
      'Code without its notes (docs/CODE_NOTES.md). Write the notes. The ledger lists only the files that had none when the rule came in; do not add to it.'
    ).toEqual([])
  })

  it('keeps no stale entry on the ledger', () => {
    const stale = ledger.filter((file) => !(file in measured.files))

    expect(
      stale.map((file) => `    "${file}",`),
      'These files have their notes now, or are gone. Delete their lines from codeNotesBaseline.json in the same change; the ledger only shrinks. UPDATE_CODE_NOTES=1 does it for you.'
    ).toEqual([])
  })

  it('drops entries on an update and never adds one', () => {
    const before = ['src/a.ts', 'src/b.ts', 'src/c.ts']

    expect(shrunk(before, ['src/c.ts', 'src/new.ts', 'src/a.ts'])).toEqual(['src/a.ts', 'src/c.ts'])
    expect(shrunk([], ['src/new.ts'])).toEqual([])
  })

  describe('the rule', () => {
    it('wants a doc comment before the first line of code of a module', () => {
      const intro = ['/**', ' * Adds up the lines of an invoice.', ' */']

      expect(missingNotes([...intro, "import { ref } from 'vue'"].join('\n'), 'a.ts')).toEqual([])
      expect(
        missingNotes(['// eslint-disable-next-line', ...intro, 'export {}'].join('\n'), 'a.ts')
      ).toEqual([])
      for (const start of [
        ["import { ref } from 'vue'", ...intro],
        ['// An intro is a doc comment.', 'export {}'],
        ['// /** A doc comment inside a line comment is none. */', 'export {}'],
        ['/** @vitest-environment node */', 'export {}'],
        ['/* eslint-disable no-console */', 'export {}'],
        [''],
      ]) {
        expect(missingNotes(start.join('\n'), 'a.ts')).toEqual(['line 1: no intro at the top'])
      }
    })

    it('wants the intro of a component first thing inside <script setup>', () => {
      const component = (setup: string[]): string =>
        [
          '<!-- A comment above the template is not the intro. -->',
          '<template>',
          '  <p>{{ total }}</p>',
          '</template>',
          '<script lang="ts">',
          '/** The intro belongs to the other script. */',
          'export const ROWS = 3',
          '</script>',
          '<script setup lang="ts">',
          ...setup,
          '</script>',
        ].join('\n')

      expect(
        missingNotes(
          component(['/** Shows the total of an invoice. */', 'const total = 1']),
          'A.vue'
        )
      ).toEqual([])
      expect(missingNotes(component(['const total = 1']), 'A.vue')).toEqual([
        'line 9: no intro first thing inside <script setup>',
      ])
      for (const withoutSetup of [
        '<template>\n  <p />\n</template>',
        '<script lang="ts">/** An intro. */ export default {}</script>',
      ]) {
        expect(missingNotes(withoutSetup, 'A.vue')).toEqual([
          'line 1: no <script setup> to hold the intro',
        ])
      }
    })

    it('wants a note above a function of 30 lines, on the statement or property that holds it', () => {
      const blockNote = ['  // Fills the list.']
      const code = [
        '/** A module. */',
        "import { watch } from 'vue'",
        ...fn('function declared() {', '}', blockNote),
        '// Adds up.',
        ...fn('export const noted = () => {', '}', blockNote),
        ...fn('const stored = defineStore("s", () => {', '})', blockNote),
        'export const handlers = {',
        '  /** Saves the form. */',
        ...fn('  save() {', '  },', blockNote),
        ...fn('  reset: () => {', '  },', blockNote),
        '}',
        '',
        '// A note with a blank line under it is not above the function.',
        '',
        ...fn('watch(source, async () => {', '})', blockNote),
        '// @ts-expect-error an instruction to a tool is no note',
        ...fn('onMounted(() => {', '})', blockNote),
        ...fn('const short = () => {', '}', [], LONG_FUNCTION_LINES - 3),
      ].join('\n')

      expect(missingNotes(code, 'a.ts')).toEqual([
        'line 3: declared() has 30 lines and no note above it',
        'line 66: stored() has 30 lines and no note above it',
        'line 130: reset() has 30 lines and no note above it',
        'line 165: watch() has 30 lines and no note above it',
        'line 197: onMounted() has 30 lines and no note above it',
      ])
      expect(
        missingNotes(
          [
            '/** One comment is the intro and the note. */',
            ...fn('function only() {', '}', blockNote),
          ].join('\n'),
          'a.ts'
        )
      ).toEqual([])
    })

    it('wants a // line of its own inside a function of 30 lines', () => {
      const check = (inside: string[], statements = LONG_FUNCTION_LINES - 2): string[] =>
        missingNotes(
          [
            '/** A module. */',
            '/** A sample. */',
            ...fn('export function sample() {', '}', inside, statements),
          ].join('\n'),
          'a.ts'
        )
      const noBlockNote = ['line 3: sample() has 30 lines and no block note inside']

      expect(check([])).toEqual(noBlockNote)
      expect(check(['  // Fills the list.'])).toEqual([])
      expect(check(['  /* A block comment is not a line of its own kind. */'])).toEqual(noBlockNote)
      expect(check(['  /** Nor is a doc comment. */'])).toEqual(noBlockNote)
      expect(check(['  // eslint-disable-next-line no-console', '  // TODO write this'])).toEqual(
        noBlockNote
      )
      expect(
        check(['  const text = `', '  // inside a string', '  `'], LONG_FUNCTION_LINES - 5)
      ).toEqual(noBlockNote)
      expect(
        check(['  const y = 2 // a note shares no line with code'], LONG_FUNCTION_LINES - 3)
      ).toEqual(noBlockNote)
      expect(check([], LONG_FUNCTION_LINES - 3)).toEqual([])
    })

    it('takes a sentence for a note, not a tag, a tool instruction or a reminder', () => {
      for (const note of [
        '/** Adds up. */',
        '/**\n * @see Foo\n *\n * Adds up.\n */',
        '// 3 tries, then the caller gives up',
      ]) {
        expect(saysSomething(note), note).toBe(true)
      }
      for (const comment of [
        '/** @param a the first */',
        '// @ts-expect-error',
        '// eslint-disable-next-line',
        '// prettier-ignore',
        '/// <reference types="vite/client" />',
        '// TODO: write this',
        '// ---',
        '',
      ]) {
        expect(saysSomething(comment), comment).toBe(false)
      }
    })
  })
})

/**
 * What an update keeps of the ledger: the listed files that still miss a
 * note, sorted. A file that was never listed cannot get in this way.
 */
function shrunk(listed: string[], offenders: string[]): string[] {
  const missing = new Set(offenders)
  return listed.filter((file) => missing.has(file)).sort()
}

/** The listed files. A missing ledger file is an empty list: the rule then holds for every file. */
function readLedger(): string[] {
  if (!existsSync(LEDGER)) {
    return []
  }
  const { files } = JSON.parse(readFileSync(LEDGER, 'utf8')) as { files?: unknown }
  if (!Array.isArray(files) || files.some((file) => typeof file !== 'string')) {
    throw new Error(`${LEDGER} holds its paths in "files".`)
  }
  return files
}

function writeLedger(files: string[]): void {
  writeFileSync(LEDGER, `${JSON.stringify({ _comment: LEDGER_COMMENT, files }, null, 2)}\n`)
}

/**
 * The lines of a function: `open`, the lines `inside`, that many statements,
 * `close`. With nothing but a comment inside it has 30 lines of code.
 */
function fn(
  open: string,
  close: string,
  inside: string[] = [],
  statements = LONG_FUNCTION_LINES - 2
): string[] {
  const body = Array.from({ length: statements }, (_, index) => `  const value${index} = ${index}`)
  return [open, ...inside, ...body, close]
}
