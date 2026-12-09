// @vitest-environment node
import {
  existsSync,
  mkdirSync,
  mkdtempSync,
  readdirSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join, relative, sep } from 'node:path'
import { fileURLToPath } from 'node:url'
import { afterAll, describe, expect, it } from 'vitest'

/**
 * Text below the floor per source file: `text-[9px]` and `text-[10px]`, with
 * any variant, under `src/`. Readable text is never below 12 px and a badge
 * or counter never below 11 px (docs/FRONTEND_CONVENTIONS.md, "Typography").
 *
 * Every use that existed when the gate came in is frozen in
 * `smallTextLedger.json`, compared exactly as the raw colour ledger is: a
 * file that gains a use fails, and a file that loses one fails until the
 * ledger is regenerated, so the ledger only ever shrinks.
 *
 * Moved a file onto the scale? Regenerate the ledger in the same change and
 * review the diff — removals and smaller numbers only:
 * `docker compose exec -T -e UPDATE_SMALL_TEXT_LEDGER=1 frontend npx vitest run tests/unit/style/smallTextLedger.spec.ts`
 */

/**
 * The size utility itself, whatever variant comes before it (`sm:`,
 * `group-hover/f:`, `[&>span]:`) and with or without a line height after it
 * (`text-[10px]/4`, `text-[10px]/[14px]`).
 */
const SMALL_TEXT = /(?<![\w-])text-\[(?:9|10)px\](?:\/(?:[\w.]+|\[[^\]\s]+\]))?(?![\w/[-])/g
const SOURCE_EXTENSIONS = ['.ts', '.vue']
const EXCLUDED_DIRECTORIES = ['src/generated']
const FRONTEND_ROOT = fileURLToPath(new URL('../../..', import.meta.url))
const LEDGER = fileURLToPath(new URL('./smallTextLedger.json', import.meta.url))
/** Guard against a vacuous pass if the scan breaks (1,115 files on 2026-12-09). */
const MIN_EXPECTED_FILES = 800

interface Scan {
  scanned: number
  /** "src/path/File.vue" => uses of text below the floor */
  files: Record<string, number>
}

const measured = scanSmallText(FRONTEND_ROOT)
if (process.env.UPDATE_SMALL_TEXT_LEDGER === '1') {
  writeLedger(measured)
}
const ledger = readLedger()

describe('small text ledger', () => {
  it('scans the whole source tree', () => {
    expect(measured.scanned).toBeGreaterThan(MIN_EXPECTED_FILES)
  })

  it('puts no text below the floor into a file that had none', () => {
    const joined = Object.entries(measured.files).filter(([file]) => !(file in ledger))

    expect(
      joined.map(([file, uses]) => `${file}: ${uses}`),
      'New 9 px or 10 px text. Use text-xs or type-meta for text, text-[11px] for a badge or counter (docs/FRONTEND_CONVENTIONS.md, "Typography").'
    ).toEqual([])
  })

  it('lets a listed file only lose text below the floor', () => {
    const grown = Object.entries(ledger).filter(
      ([file, frozen]) => (measured.files[file] ?? 0) > frozen
    )

    expect(
      grown.map(([file, frozen]) => `${file}: ${frozen} → ${measured.files[file]}`),
      'A file on the ledger gained 9 px or 10 px text. Use the type scale instead.'
    ).toEqual([])
  })

  it('keeps the ledger exact once a file loses some', () => {
    const shrunk = Object.entries(ledger).filter(
      ([file, frozen]) => (measured.files[file] ?? 0) < frozen
    )

    expect(
      shrunk.map(([file, frozen]) => `${file}: ${frozen} → ${measured.files[file] ?? 0}`),
      'These files use less small text than the ledger allows. Regenerate it with UPDATE_SMALL_TEXT_LEDGER=1 to lock the progress in.'
    ).toEqual([])
  })

  describe('on a scratch tree', () => {
    const root = mkdtempSync(join(tmpdir(), 'small-text-ledger-'))
    afterAll(() => rmSync(root, { recursive: true, force: true }))

    it('counts 9 px and 10 px with any variant or line height and skips the floor, larger sizes and generated code', () => {
      write(
        root,
        'src/Small.vue',
        `<span class="text-[10px] sm:text-[9px] md:hover:text-[10px]">x</span>`
      )
      write(
        root,
        'src/Variants.vue',
        `<span class="group-hover/f:text-[10px] [&>span]:text-[9px] text-[10px]/4 text-[9px]/[14px] text-[10px]!">x</span>`
      )
      write(root, 'src/small.ts', `export const size = 'text-[10px]'`)
      write(
        root,
        'src/Clean.vue',
        [
          '<span class="text-[11px] text-xs type-meta type-label">ok</span>',
          '<span class="text-[100px] leading-[10px] max-w-[10px]">not a size below the floor</span>',
        ].join('\n')
      )
      write(root, 'src/generated/schemas.ts', `export const x = 'text-[9px]'`)

      expect(scanSmallText(root).files).toEqual({
        'src/Small.vue': 3,
        'src/Variants.vue': 5,
        'src/small.ts': 1,
      })
    })
  })
})

function scanSmallText(frontendRoot: string): Scan {
  const scan: Scan = { scanned: 0, files: {} }
  for (const path of sourceFiles(join(frontendRoot, 'src'))) {
    const file = relative(frontendRoot, path).split(sep).join('/')
    const uses = readFileSync(path, 'utf8').match(SMALL_TEXT)?.length ?? 0
    scan.scanned++
    if (uses > 0) {
      scan.files[file] = uses
    }
  }
  return scan
}

function* sourceFiles(directory: string): Generator<string> {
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

function readLedgerFile(): { recorded?: string; files?: Record<string, number> } | null {
  return existsSync(LEDGER) ? JSON.parse(readFileSync(LEDGER, 'utf8')) : null
}

function readLedger(): Record<string, number> {
  const file = readLedgerFile()
  if (file === null) {
    throw new Error(`Missing ${LEDGER}. Record it once with UPDATE_SMALL_TEXT_LEDGER=1.`)
  }
  return file.files ?? {}
}

/**
 * Shrink-only: the first recording freezes every file; after that a
 * regeneration drops clean files and lowers shrunk ones, never adds or raises one.
 */
function writeLedger(current: Scan): void {
  const previous = readLedgerFile()
  const today = new Date().toISOString().slice(0, 10)
  const base = previous?.files ?? current.files
  const files = Object.fromEntries(
    Object.keys(base)
      .filter((file) => file in current.files)
      .sort()
      .map((file) => [file, Math.min(current.files[file], base[file])])
  )
  const payload = {
    _comment:
      'text-[9px] and text-[10px] per file (tests/unit/style/smallTextLedger.spec.ts). Frozen uses only; entries may shrink or disappear, never grow or be added. Regenerate with UPDATE_SMALL_TEXT_LEDGER=1 and review the diff.',
    recorded: previous?.recorded ?? today,
    updated: today,
    counts: {
      files: Object.keys(files).length,
      uses: Object.values(files).reduce((sum, uses) => sum + uses, 0),
    },
    files,
  }
  writeFileSync(LEDGER, `${JSON.stringify(payload, null, 2)}\n`)
}

function write(root: string, file: string, contents: string): void {
  const path = join(root, file)
  mkdirSync(dirname(path), { recursive: true })
  writeFileSync(path, contents)
}
