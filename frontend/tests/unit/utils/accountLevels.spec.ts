// @vitest-environment node
import { readdirSync, readFileSync } from 'node:fs'
import { join, relative, sep } from 'node:path'
import { fileURLToPath } from 'node:url'
import { parse as parseSfc, type SFCTemplateBlock } from '@vue/compiler-sfc'
import ts from 'typescript'
import { describe, expect, it } from 'vitest'
import {
  AdminSignupCode,
  createAdminSignupCode_Body,
  LevelChangeNotice,
  startPayFirstCheckout_Body,
} from '@/generated/api-schemas'
import {
  ASSIGNABLE_LEVELS,
  hasHighestPlanForSale,
  hasPaidOrAdminLevel,
  isAtLeastLevel,
  isPaidLevel,
  isSellableLevel,
  isTopLevel,
  LEVEL_ORDER,
  levelBadgeClass,
  NEW_CODE_LEVELS,
  PAID_LEVELS,
  planRank,
  RECOMMENDED_LEVEL,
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

type TemplateRoot = NonNullable<SFCTemplateBlock['ast']>
type TemplateChild = TemplateRoot['children'][number]

const LEVEL_CODE = new RegExp(`\\b(?:${LEVEL_ORDER.join('|')})\\b`, 'g')

/**
 * Whether the text of a source file names a level twice, in code or not. A
 * file that does not cannot hold a list, and parsing every file is slow
 * enough to run into the timeout on a busy runner.
 */
function namesTwoLevels(source: string): boolean {
  return (source.match(LEVEL_CODE)?.length ?? 0) >= 2
}

/**
 * The arrays in the code of a source file that hold two or more level codes
 * as strings, read with the TypeScript parser. One code alone is a
 * comparison, not a list, and a map keyed by level (`{ PRO: … }`) is data
 * per level, so neither counts; nor does an index (`icons[level]`). Only
 * code is read: comments, the text inside a string, and the text of a Vue
 * template are not, so a list written there as an example is no offender.
 */
function levelLists(source: string, fileName = 'source.ts'): string[] {
  if (!namesTwoLevels(source)) {
    return []
  }
  const found: string[] = []
  for (const code of codeOf(source, fileName)) {
    const file = ts.createSourceFile(fileName, code, ts.ScriptTarget.Latest, true, ts.ScriptKind.TS)
    const visit = (node: ts.Node): void => {
      const codes = levelCodes(node).filter((level) => planRank(level) >= 0)
      if (codes.length >= 2) {
        found.push(node.getText(file).replace(/\s+/g, ' '))
      }
      ts.forEachChild(node, visit)
    }
    visit(file)
  }
  return found
}

/** The string entries of an array or a tuple type; empty for any other node. */
function levelCodes(node: ts.Node): string[] {
  if (ts.isArrayLiteralExpression(node)) {
    return node.elements.filter(ts.isStringLiteralLike).map((entry) => entry.text)
  }
  if (ts.isTupleTypeNode(node)) {
    return node.elements
      .filter(ts.isLiteralTypeNode)
      .map((entry) => entry.literal)
      .filter(ts.isStringLiteralLike)
      .map((entry) => entry.text)
  }
  return []
}

/**
 * The code of a source file: a `.ts` module whole; of a `.vue` file its
 * script blocks and the expressions of its template (directive values and
 * `{{ }}`), each wrapped in brackets so it reads as one expression.
 */
function codeOf(source: string, fileName: string): string[] {
  if (!fileName.endsWith('.vue')) {
    return [source]
  }
  const { descriptor } = parseSfc(source, { filename: fileName })
  const scripts = [descriptor.script, descriptor.scriptSetup].flatMap((block) =>
    block === null ? [] : [block.content]
  )
  const root = descriptor.template?.ast
  const expressions = root === undefined ? [] : root.children.flatMap(templateExpressions)
  return [...scripts, ...expressions.map((expression) => `(${expression})`)]
}

function templateExpressions(node: TemplateChild): string[] {
  if ('props' in node) {
    const bound = node.props.flatMap((prop) =>
      'exp' in prop && prop.exp !== undefined && 'content' in prop.exp ? [prop.exp.content] : []
    )
    return [...bound, ...node.children.flatMap(templateExpressions)]
  }
  if ('content' in node && typeof node.content === 'object' && 'content' in node.content) {
    const { content } = node.content
    return typeof content === 'string' ? [content] : []
  }
  return []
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

  it('reads the levels of a new sign-up code from the create request, without Legacy Pro', () => {
    expect(NEW_CODE_LEVELS).toBe(createAdminSignupCode_Body.shape.level.options)
    expect(NEW_CODE_LEVELS).toEqual(['NEW', ...SELLABLE_LEVELS])
    expect(NEW_CODE_LEVELS).not.toContain('LPRO')
    expect(ASSIGNABLE_LEVELS).toContain('LPRO')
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

  it.each(['EDU', 'CORE', 'PRO', 'LPRO', 'TEAM', 'BUSINESS'])(
    'counts %s as a paid level',
    (level) => {
      expect(isPaidLevel(level)).toBe(true)
    }
  )

  it.each(['NEW', 'ADMIN', 'ANONYMOUS', 'GOLD', 'pro', '', null, undefined])(
    'does not count %s as a paid level',
    (level) => {
      expect(isPaidLevel(level)).toBe(false)
    }
  )

  it('ranks the levels in their order and a code that is no level below all of them', () => {
    expect(planRank('NEW')).toBe(0)
    expect(planRank('NEW')).toBeLessThan(planRank('EDU'))
    expect(planRank('EDU')).toBeLessThan(planRank('CORE'))
    expect(planRank('CORE')).toBeLessThan(planRank('PRO'))
    expect(planRank('PRO')).toBeLessThan(planRank('LPRO'))
    expect(planRank('LPRO')).toBeLessThan(planRank('TEAM'))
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

  it('sells the seats, Team and Business, and never Legacy Pro', () => {
    expect(['EDU', 'CORE', 'PRO', 'TEAM', 'BUSINESS'].map(isSellableLevel)).toEqual([
      true,
      true,
      true,
      true,
      true,
    ])
    expect(isSellableLevel('LPRO')).toBe(false)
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
    expect(
      ['EDU', 'CORE', 'PRO', 'LPRO', 'TEAM', 'BUSINESS', 'ADMIN'].map(hasPaidOrAdminLevel)
    ).toEqual([true, true, true, true, true, true, true])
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
    expect(
      ['NEW', 'EDU', 'CORE', 'PRO', 'LPRO', 'TEAM', 'GOLD', null, undefined].map(isTopLevel)
    ).toEqual([false, false, false, false, false, false, false, false, false])
  })

  it('recommends CORE, a level a checkout sells', () => {
    expect(RECOMMENDED_LEVEL).toBe('CORE')
    expect(isSellableLevel(RECOMMENDED_LEVEL)).toBe(true)
  })

  it('counts a plan as the highest when nothing for sale ranks above it', () => {
    const seats = [{ id: 'EDU' }, { id: 'CORE' }, { id: 'PRO' }]

    expect(
      ['PRO', 'LPRO', 'TEAM', 'BUSINESS'].map((level) => hasHighestPlanForSale(level, seats))
    ).toEqual([true, true, true, true])
    expect(['EDU', 'CORE'].map((level) => hasHighestPlanForSale(level, seats))).toEqual([
      false,
      false,
    ])
    // Team is for sale here, so PRO is no longer the top.
    expect(hasHighestPlanForSale('PRO', [...seats, { id: 'TEAM' }])).toBe(false)
    expect(hasHighestPlanForSale('TEAM', [...seats, { id: 'TEAM' }])).toBe(true)
  })

  it('counts no plan as the highest for the free level, and none where nothing is for sale', () => {
    expect(hasHighestPlanForSale('NEW', [{ id: 'EDU' }])).toBe(false)
    expect(hasHighestPlanForSale('BUSINESS', [])).toBe(false)
    expect(hasHighestPlanForSale('GOLD', [{ id: 'EDU' }])).toBe(false)
    expect(hasHighestPlanForSale(null, [{ id: 'EDU' }])).toBe(false)
    expect(hasHighestPlanForSale(undefined, [{ id: 'EDU' }])).toBe(false)
  })

  it('does not let a plan the order does not know stand above a level', () => {
    // A tier this build cannot rank is offered, but it is no step up it can name.
    expect(hasHighestPlanForSale('PRO', [{ id: 'EDU' }, { id: 'STUDIO' }])).toBe(true)
  })

  it('gives each level its badge and a code that is no level the badge of the free one', () => {
    expect(levelBadgeClass('NEW')).toBe('badge-level badge-new')
    expect(levelBadgeClass('EDU')).toBe('badge-level badge-edu')
    expect(levelBadgeClass('CORE')).toBe('badge-level badge-core')
    expect(levelBadgeClass('PRO')).toBe('badge-level badge-pro')
    expect(levelBadgeClass('LPRO')).toBe('badge-level badge-lpro')
    expect(levelBadgeClass('TEAM')).toBe('badge-level badge-team')
    expect(levelBadgeClass('BUSINESS')).toBe('badge-level badge-business')
    expect(levelBadgeClass('ADMIN')).toBe('badge-level badge-admin')
    expect(levelBadgeClass('GOLD')).toBe('badge-level badge-new')
    expect(levelBadgeClass('ANONYMOUS')).toBe('badge-level badge-new')
  })
})

describe('what every level needs outside the level module', () => {
  const LOCALES = ['en', 'de', 'es', 'fr', 'tr']

  /** One namespace file of a locale, parsed. */
  function messages(locale: string, file: string): Record<string, never> {
    return JSON.parse(readFileSync(join(SRC, 'i18n/locales', locale, file), 'utf8'))
  }

  it('has a badge rule for every level and plan tokens in both themes for every paid level', () => {
    const css = readFileSync(join(SRC, 'style.css'), 'utf8')
    for (const level of LEVEL_ORDER) {
      const badge = levelBadgeClass(level).split(' ')[1]
      expect(badge, level).toBe(`badge-${level.toLowerCase()}`)
      expect(css, badge).toContain(`.${badge} {`)
    }
    // Each token is written once for the light theme and once for the dark one.
    for (const level of PAID_LEVELS) {
      for (const part of ['accent', 'soft', 'ink']) {
        const token = `--plan-${level.toLowerCase()}-${part}:`
        expect(css.split(token).length - 1, token).toBe(2)
      }
    }
  })

  it.each(LOCALES)('names every level in %s, wherever a level is named', (locale) => {
    const admin = messages(locale, 'admin.json').admin as Record<string, never>
    const settings = messages(locale, 'settings.json') as Record<string, never>
    const missing: string[] = []
    // A level without a name would be shown as a key path or as its bare code.
    for (const level of LEVEL_ORDER) {
      if (!admin['users']['levelName'][level]) missing.push(`admin.users.levelName.${level}`)
    }
    for (const level of ASSIGNABLE_LEVELS) {
      if (!admin['signupCodes']['levels'][level]) missing.push(`admin.signupCodes.levels.${level}`)
    }
    for (const level of PAID_LEVELS) {
      const key = level.toLowerCase()
      if (!settings['subscription']['plans'][key]) missing.push(`subscription.plans.${key}`)
      if (!settings['paywall']['plans'][key]?.['tagline']) {
        missing.push(`paywall.plans.${key}.tagline`)
      }
    }

    expect(missing).toEqual([])
  })

  it('calls Legacy Pro by its name in every locale, never by its code', () => {
    for (const locale of LOCALES) {
      const admin = messages(locale, 'admin.json').admin as Record<string, never>
      const settings = messages(locale, 'settings.json') as Record<string, never>
      expect(admin['users']['levelName']['LPRO'], locale).toBe('Legacy Pro')
      expect(admin['signupCodes']['levels']['LPRO'], locale).toBe('Legacy Pro')
      expect(settings['subscription']['plans']['lpro'], locale).toBe('Legacy Pro')
    }
  })
})

describe('level lists in the frontend sources', () => {
  it('finds a hand-written level list and ignores what is not one', () => {
    expect(levelLists("const paid = ['PRO', 'TEAM', 'BUSINESS']")).toEqual([
      "['PRO', 'TEAM', 'BUSINESS']",
    ])
    expect(levelLists('z.enum(["NEW",\n  "PRO"])')).toEqual(['["NEW", "PRO"]'])
    expect(levelLists("['BUSINESS', 'ADMIN'].includes(level)")).toHaveLength(1)
    // The comments name two levels, so the parser reads these two and not only the text filter.
    expect(levelLists("const free = ['NEW', 'ANONYMOUS'] // not PRO")).toEqual([])
    expect(levelLists("const words = ['new', 'pro', 'team'] // not NEW, PRO")).toEqual([])
    expect(levelLists("if (level === 'PRO' || level === 'TEAM') {}")).toEqual([])
    expect(levelLists("const icons = { NEW: 'a', PRO: 'b', TEAM: 'c' }")).toEqual([])
    expect(levelLists("badges[paid ? 'PRO' : 'NEW']")).toEqual([])
    expect(levelLists("type Paid = ['PRO', 'TEAM']")).toEqual(["['PRO', 'TEAM']"])
  })

  it('reads only code, not a comment, a string or the text of a template', () => {
    expect(levelLists("/** Example: ['PRO', 'TEAM'] */\nexport {}")).toEqual([])
    expect(levelLists("// ['PRO', 'TEAM']\nexport {}")).toEqual([])
    expect(levelLists("const hint = \"Pick one of ['PRO', 'TEAM']\"")).toEqual([])
    expect(levelLists('const hint = `Pick one of ["PRO", "TEAM"]`')).toEqual([])
    expect(
      levelLists("<template><p>['PRO', 'TEAM']</p><!-- ['PRO', 'TEAM'] --></template>", 'A.vue')
    ).toEqual([])
  })

  it('reads the script blocks and the template expressions of a component', () => {
    const component = [
      '<script setup lang="ts">',
      "const paid = ['PRO', 'TEAM']",
      '</script>',
      '<template>',
      "  <span v-if=\"['TEAM', 'BUSINESS'].includes(level)\">{{ ['NEW', 'PRO'].join() }}</span>",
      '</template>',
    ].join('\n')
    expect(levelLists(component, 'A.vue')).toEqual([
      "['PRO', 'TEAM']",
      "['TEAM', 'BUSINESS']",
      "['NEW', 'PRO']",
    ])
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
      for (const list of levelLists(readFileSync(path, 'utf8'), file)) {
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
