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
 * Raw Tailwind status ink per source file: `text-green-600`, `dark:text-amber-400`
 * and the like under `src/`. A raw shade is picked per file and misses AA in one
 * theme or another; the status tokens and `.status-pill` hold it in light, dark
 * and OLED (docs/FRONTEND_CONVENTIONS.md, "Status colours").
 *
 * Every use that existed when the gate came in is frozen in
 * `rawColorLedger.json`, compared exactly as the locale ledger is: a file that
 * gains a use fails, and a file that loses one fails until the ledger is
 * regenerated, so the ledger only ever shrinks. The house error copy, the
 * adjacent pair `text-red-600 dark:text-red-400` (AGENTS.md), is not counted;
 * either class on its own is.
 *
 * Moved a file onto the tokens? Regenerate the ledger in the same change and
 * review the diff — removals and smaller numbers only:
 * `docker compose exec -T -e UPDATE_RAW_COLOR_LEDGER=1 frontend npx vitest run tests/unit/style/rawColorLedger.spec.ts`
 */

const RAW_STATUS_INK =
  /(?<![\w:/-])(?:[\w-]+:)*text-(?:green|red|amber|blue|purple|yellow|emerald|orange)-[4-7]00(?:\/\d+)?(?![\w/-])/g
/** Each match holds two of the uses RAW_STATUS_INK counts. */
const HOUSE_ERROR_INK =
  /(?<![\w:/-])(?:text-red-600\s+dark:text-red-400|dark:text-red-400\s+text-red-600)(?![\w/-])/g
const SOURCE_EXTENSIONS = ['.ts', '.vue']
const EXCLUDED_DIRECTORIES = ['src/generated']
const FRONTEND_ROOT = fileURLToPath(new URL('../../..', import.meta.url))
const LEDGER = fileURLToPath(new URL('./rawColorLedger.json', import.meta.url))
/** Guard against a vacuous pass if the scan breaks (1,115 files on 2026-12-09). */
const MIN_EXPECTED_FILES = 800

interface Scan {
  scanned: number
  /** "src/path/File.vue" => raw status ink uses */
  files: Record<string, number>
}

const measured = scanRawStatusInk(FRONTEND_ROOT)
if (process.env.UPDATE_RAW_COLOR_LEDGER === '1') {
  writeLedger(measured)
}
const ledger = readLedger()

describe('raw status colour ledger', () => {
  it('scans the whole source tree', () => {
    expect(measured.scanned).toBeGreaterThan(MIN_EXPECTED_FILES)
  })

  it('puts no raw status colour into a file that had none', () => {
    const joined = Object.entries(measured.files).filter(([file]) => !(file in ledger))

    expect(
      joined.map(([file, uses]) => `${file}: ${uses}`),
      'New raw status colour(s). Use .status-pill or the --status-* tokens (docs/FRONTEND_CONVENTIONS.md, "Status colours").'
    ).toEqual([])
  })

  it('lets a listed file only lose raw status colours', () => {
    const grown = Object.entries(ledger).filter(
      ([file, frozen]) => (measured.files[file] ?? 0) > frozen
    )

    expect(
      grown.map(([file, frozen]) => `${file}: ${frozen} → ${measured.files[file]}`),
      'A file on the ledger gained raw status colours. Use .status-pill or the --status-* tokens instead.'
    ).toEqual([])
  })

  it('keeps the ledger exact once a file loses some', () => {
    const shrunk = Object.entries(ledger).filter(
      ([file, frozen]) => (measured.files[file] ?? 0) < frozen
    )

    expect(
      shrunk.map(([file, frozen]) => `${file}: ${frozen} → ${measured.files[file] ?? 0}`),
      'These files use fewer raw status colours than the ledger allows. Regenerate it with UPDATE_RAW_COLOR_LEDGER=1 to lock the progress in.'
    ).toEqual([])
  })

  describe('on a scratch tree', () => {
    const root = mkdtempSync(join(tmpdir(), 'raw-color-ledger-'))
    afterAll(() => rmSync(root, { recursive: true, force: true }))

    it('counts raw status ink with any variant, a red class without its pair included, and skips tokens, other shades and the paired house error copy', () => {
      write(
        root,
        'src/Raw.vue',
        `<span class="text-green-600 dark:text-amber-400 hover:text-blue-700 text-purple-500/80">x</span>`
      )
      write(root, 'src/raw.ts', `export const tone = 'text-orange-600'`)
      write(
        root,
        'src/LoneRed.vue',
        [
          `<p :class="ok ? 'text-[var(--status-success-text)]' : 'text-red-600'">No</p>`,
          '<p class="text-red-700 dark:text-red-400">almost the house copy</p>',
          '<p class="hover:text-red-600 dark:text-red-400">a variant, not the pair</p>',
        ].join('\n')
      )
      write(
        root,
        'src/Clean.vue',
        [
          '<p class="text-sm text-red-600 dark:text-red-400">error</p>',
          `<p :class="['font-medium dark:text-red-400 text-red-600']">error</p>`,
          '<span class="status-pill status-pill--success text-[var(--status-success-text)]" />',
          '<span class="text-gray-600 text-green-300 bg-green-500 border-red-600" />',
        ].join('\n')
      )
      write(root, 'src/generated/schemas.ts', `export const x = 'text-green-600'`)

      expect(scanRawStatusInk(root).files).toEqual({
        'src/LoneRed.vue': 5,
        'src/Raw.vue': 4,
        'src/raw.ts': 1,
      })
    })
  })
})

function scanRawStatusInk(frontendRoot: string): Scan {
  const scan: Scan = { scanned: 0, files: {} }
  for (const path of sourceFiles(join(frontendRoot, 'src'))) {
    const file = relative(frontendRoot, path).split(sep).join('/')
    const source = readFileSync(path, 'utf8')
    const uses =
      (source.match(RAW_STATUS_INK)?.length ?? 0) - 2 * (source.match(HOUSE_ERROR_INK)?.length ?? 0)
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
    throw new Error(`Missing ${LEDGER}. Record it once with UPDATE_RAW_COLOR_LEDGER=1.`)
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
      'Raw Tailwind status ink per file (tests/unit/style/rawColorLedger.spec.ts). Frozen uses only; entries may shrink or disappear, never grow or be added. Regenerate with UPDATE_RAW_COLOR_LEDGER=1 and review the diff.',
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
