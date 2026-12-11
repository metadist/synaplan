// @vitest-environment node
import { readdirSync, readFileSync } from 'node:fs'
import { join, relative, sep } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
import {
  AdminSignupCode,
  LevelChangeNotice,
  startPayFirstCheckout_Body,
} from '@/generated/api-schemas'
import {
  ASSIGNABLE_LEVELS,
  hasPaidOrAdminLevel,
  isAtLeastLevel,
  isPaidLevel,
  isSellableLevel,
  isTopLevel,
  LEVEL_ORDER,
  levelBadgeClass,
  PAID_LEVELS,
  planRank,
  SELLABLE_LEVELS,
} from '@/utils/accountLevels'

/**
 * The frontend's level lists come from the generated API schemas, and no
 * other file under `src/` writes one of its own. The second half scans the
 * sources for that, the frontend twin of the backend's `AccountLevelListsTest`.
 */

const SRC = fileURLToPath(new URL('../../../src', import.meta.url))
/** The module that owns the lists, and the generated schemas it reads them from. */
const SKIPPED = ['utils/accountLevels.ts', 'generated/']
/** Files that may still write a level list. It starts empty and stays empty. */
const ALLOWED: string[] = []
/** Guard against a vacuous pass if the walk breaks. */
const MIN_EXPECTED_FILES = 500

function* sourceFiles(directory: string): Generator<string> {
  for (const entry of readdirSync(directory, { withFileTypes: true })) {
    const path = join(directory, entry.name)
    if (entry.isDirectory()) {
      yield* sourceFiles(path)
    } else if (entry.name.endsWith('.ts') || entry.name.endsWith('.vue')) {
      yield path
    }
  }
}

/**
 * The array literals in a source text that hold two or more level codes as
 * quoted strings. One code alone is a comparison, not a list, and a map
 * keyed by level (`{ PRO: … }`) is data per level, so neither counts. A
 * bracket right after a name, `)` or `]` reads one entry (`icons[level]`)
 * and is no array, so it is skipped.
 */
function levelLists(source: string): string[] {
  const found: string[] = []
  for (const literal of source.matchAll(/(?<![\w)\]])\[([^[\]]*)\]/g)) {
    const codes = [...literal[1].matchAll(/(['"`])([A-Z]+)\1/g)]
      .map((quoted) => quoted[2])
      .filter((code) => planRank(code) >= 0)
    if (codes.length >= 2) {
      found.push(literal[0].replace(/\s+/g, ' '))
    }
  }
  return found
}

describe('accountLevels', () => {
  it('reads the order from the generated enum', () => {
    expect(LEVEL_ORDER).toBe(LevelChangeNotice.shape.level.options)
    expect(LEVEL_ORDER[0]).toBe('NEW')
    expect(LEVEL_ORDER[LEVEL_ORDER.length - 1]).toBe('ADMIN')
  })

  it('reads the assignable and the sellable levels from the generated enums', () => {
    expect(ASSIGNABLE_LEVELS).toBe(AdminSignupCode.shape.level.options)
    expect(SELLABLE_LEVELS).toBe(startPayFirstCheckout_Body.shape.plan.options)
  })

  it('takes the paid levels from between the free level and ADMIN', () => {
    expect(PAID_LEVELS).toEqual(LEVEL_ORDER.slice(1, -1))
    expect(PAID_LEVELS).not.toContain('NEW')
    expect(PAID_LEVELS).not.toContain('ADMIN')
  })

  it('keeps the lists in step with each other', () => {
    expect(ASSIGNABLE_LEVELS).toEqual(['NEW', ...PAID_LEVELS])
    for (const level of SELLABLE_LEVELS) {
      expect(PAID_LEVELS).toContain(level)
    }
  })

  it.each(['PRO', 'TEAM', 'BUSINESS'])('counts %s as a paid level', (level) => {
    expect(isPaidLevel(level)).toBe(true)
  })

  it.each(['NEW', 'ADMIN', 'ANONYMOUS', 'GOLD', 'pro', '', null, undefined])(
    'does not count %s as a paid level',
    (level) => {
      expect(isPaidLevel(level)).toBe(false)
    }
  )

  it('ranks the levels in their order and a code that is no level below all of them', () => {
    expect(planRank('NEW')).toBe(0)
    expect(planRank('NEW')).toBeLessThan(planRank('PRO'))
    expect(planRank('PRO')).toBeLessThan(planRank('TEAM'))
    expect(planRank('TEAM')).toBeLessThan(planRank('BUSINESS'))
    expect(planRank('BUSINESS')).toBeLessThan(planRank('ADMIN'))
    expect(planRank('GOLD')).toBe(-1)
    expect(planRank('pro')).toBe(-1)
    expect(planRank(null)).toBe(-1)
    expect(planRank(undefined)).toBe(-1)
  })

  it('compares a level with a floor, and a code that is no level never reaches one', () => {
    expect(['NEW', 'PRO'].map((level) => isAtLeastLevel(level, 'TEAM'))).toEqual([false, false])
    expect(['TEAM', 'BUSINESS', 'ADMIN'].map((level) => isAtLeastLevel(level, 'TEAM'))).toEqual([
      true,
      true,
      true,
    ])
    expect(
      ['GOLD', 'team', '', null, undefined].map((level) => isAtLeastLevel(level, 'TEAM'))
    ).toEqual([false, false, false, false, false])
    expect(isAtLeastLevel('BUSINESS', 'GOLD')).toBe(false)
    expect(isAtLeastLevel('GOLD', 'GOLD')).toBe(false)
  })

  it('sells the paid levels and nothing else', () => {
    expect(['PRO', 'TEAM', 'BUSINESS'].map(isSellableLevel)).toEqual([true, true, true])
    expect(['NEW', 'ADMIN', 'GOLD', '', null, undefined].map(isSellableLevel)).toEqual([
      false,
      false,
      false,
      false,
      false,
      false,
    ])
  })

  it('says which levels already have what a plan gives', () => {
    expect(['PRO', 'TEAM', 'BUSINESS', 'ADMIN'].map(hasPaidOrAdminLevel)).toEqual([
      true,
      true,
      true,
      true,
    ])
    expect(['NEW', 'ANONYMOUS', 'GOLD', '', null, undefined].map(hasPaidOrAdminLevel)).toEqual([
      false,
      false,
      false,
      false,
      false,
      false,
    ])
  })

  it('leaves no upgrade for the highest paid level and for ADMIN', () => {
    expect(['BUSINESS', 'ADMIN'].map(isTopLevel)).toEqual([true, true])
    expect(['NEW', 'PRO', 'TEAM', 'GOLD', null, undefined].map(isTopLevel)).toEqual([
      false,
      false,
      false,
      false,
      false,
      false,
    ])
  })

  it('gives each level its badge and a code that is no level the badge of the free one', () => {
    expect(levelBadgeClass('NEW')).toBe('badge-level badge-new')
    expect(levelBadgeClass('PRO')).toBe('badge-level badge-pro')
    expect(levelBadgeClass('TEAM')).toBe('badge-level badge-team')
    expect(levelBadgeClass('BUSINESS')).toBe('badge-level badge-business')
    expect(levelBadgeClass('ADMIN')).toBe('badge-level badge-admin')
    expect(levelBadgeClass('GOLD')).toBe('badge-level badge-new')
    expect(levelBadgeClass('ANONYMOUS')).toBe('badge-level badge-new')
  })
})

describe('level lists in the frontend sources', () => {
  it('finds a hand-written level list and ignores what is not one', () => {
    expect(levelLists("const paid = ['PRO', 'TEAM', 'BUSINESS']")).toEqual([
      "['PRO', 'TEAM', 'BUSINESS']",
    ])
    expect(levelLists('z.enum(["NEW",\n  "PRO"])')).toEqual(['["NEW", "PRO"]'])
    expect(levelLists("['BUSINESS', 'ADMIN'].includes(level)")).toHaveLength(1)
    expect(levelLists("const free = ['NEW', 'ANONYMOUS']")).toEqual([])
    expect(levelLists("if (level === 'PRO' || level === 'TEAM') {}")).toEqual([])
    expect(levelLists("const icons = { NEW: 'a', PRO: 'b', TEAM: 'c' }")).toEqual([])
    expect(levelLists("const words = ['new', 'pro', 'team']")).toEqual([])
    expect(levelLists("badges[paid ? 'PRO' : 'NEW']")).toEqual([])
  })

  it('has none outside the level module', () => {
    let scanned = 0
    const offenders: string[] = []
    // Collect every level list that a file outside the module and the generated schemas writes.
    for (const path of sourceFiles(SRC)) {
      const file = relative(SRC, path).split(sep).join('/')
      if (SKIPPED.some((skipped) => file.startsWith(skipped)) || ALLOWED.includes(file)) {
        continue
      }
      scanned++
      for (const list of levelLists(readFileSync(path, 'utf8'))) {
        offenders.push(`src/${file}: ${list}`)
      }
    }

    expect(scanned).toBeGreaterThan(MIN_EXPECTED_FILES)
    expect(
      offenders,
      'A level list is written out here. Import it from @/utils/accountLevels instead.'
    ).toEqual([])
  })
})
