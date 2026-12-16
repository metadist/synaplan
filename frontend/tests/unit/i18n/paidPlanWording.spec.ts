import { describe, expect, it } from 'vitest'
import { loadAllMessages } from '@/i18n/loadAllMessages'

/**
 * The texts around a paid feature name no plan.
 *
 * Every paid level opens these features, so a gate that says "Upgrade to
 * PRO" sends a person on EDU to a plan they do not need, and "PRO" is the
 * name of one seat now. The gates say "a paid plan" in all five languages.
 * The second half keeps amounts out of the plan cards: what a plan includes
 * comes from the server, so a locale file holds a placeholder and no figure.
 */

const LOCALES = ['en', 'de', 'es', 'fr', 'tr'] as const

/** The gates and hints in front of a feature every paid level has. */
const GATE_KEYS = [
  'config.embeddingSwitch.premium.title',
  'config.embeddingSwitch.premium.body',
  'config.embeddingSwitch.premium.upgradeCta',
  'config.embeddingSwitch.premium.badge',
  'config.embeddingSwitch.premium.lockTooltip',
  'widgets.detail.userData.upgradeHint',
  'widgets.detail.nodeEditor.upgradeRequired',
  'widgets.advancedConfig.proRequired',
  'widgets.advancedConfig.paidPlanBadge',
  'mail.proOnly',
  'mail.filterHistoricalHelp',
  'promoTips.upgradePro.title',
  'promoTips.upgradePro.description',
  'promoTips.upgradePro.action',
  'summary.teamRequired',
  'summary.teamRequiredDescription',
]

/** A plan or level by its name or code, as a word of its own. */
const TIER_NAME =
  /(?<![\p{L}\p{N}])(PRO\+?|Pro|EDU|CORE|LPRO|TEAM|Team|BUSINESS|Business)(?![\p{L}\p{N}])/u

/** A currency sign or code, with or without a figure next to it. */
const AMOUNT = /[€$£]|\bEUR\b|\bUSD\b/

function flatten(tree: unknown, prefix = ''): Record<string, string> {
  if (tree === null || typeof tree !== 'object' || Array.isArray(tree)) {
    return { [prefix]: String(tree ?? '') }
  }
  const flat: Record<string, string> = {}
  for (const [key, value] of Object.entries(tree)) {
    Object.assign(flat, flatten(value, prefix ? `${prefix}.${key}` : key))
  }
  return flat
}

const catalogues = Object.fromEntries(
  LOCALES.map((locale) => [locale, flatten(loadAllMessages(locale))])
) as Record<(typeof LOCALES)[number], Record<string, string>>

describe('the texts in front of a paid feature', () => {
  it.each(LOCALES)('has every gate text in %s', (locale) => {
    const missing = GATE_KEYS.filter((key) => !catalogues[locale][key])

    expect(missing).toEqual([])
  })

  it.each(LOCALES)('names no plan in a gate text in %s', (locale) => {
    const naming = GATE_KEYS.filter((key) => TIER_NAME.test(catalogues[locale][key] ?? '')).map(
      (key) => `${key} = "${catalogues[locale][key]}"`
    )

    expect(naming).toEqual([])
  })

  it('finds a plan name and leaves other words alone (guard contract)', () => {
    expect(TIER_NAME.test('Upgrade to PRO')).toBe(true)
    expect(TIER_NAME.test('PRO+')).toBe(true)
    expect(TIER_NAME.test('Unlock more with Pro')).toBe(true)
    expect(TIER_NAME.test('Für Team- und Business-Pläne')).toBe(true)
    expect(TIER_NAME.test('Part of a paid plan')).toBe(false)
    expect(TIER_NAME.test('Premium feature')).toBe(false)
    expect(TIER_NAME.test('A professional process')).toBe(false)
  })
})

describe('the benefit lines of the plan cards', () => {
  it.each(LOCALES)('states no amount in %s', (locale) => {
    const stating = Object.entries(catalogues[locale])
      .filter(([key]) => key.startsWith('subscription.features.') || key.startsWith('auth.start.'))
      .filter(([, value]) => AMOUNT.test(value))
      .map(([key, value]) => `${key} = "${value}"`)

    expect(stating).toEqual([])
  })

  it.each(LOCALES)('has the lines of a seat in %s', (locale) => {
    const lines = [
      'includedUsage',
      'usageIncluded',
      'frontierModelsNamed',
      'moreModels',
      'openModelsOnly',
      'apiKeys',
      'reloadsItself',
    ]
    const missing = lines.filter((line) => !catalogues[locale][`subscription.features.${line}`])

    expect(missing).toEqual([])
    expect(catalogues[locale]['subscription.features.includedUsage']).toContain('{amount}')
    expect(catalogues[locale]['subscription.features.frontierModelsNamed']).toContain('{models}')
    expect(catalogues[locale]['subscription.features.moreModels']).toContain('{count}')
  })

  it.each(LOCALES)('no longer says "Everything in Pro" in %s', (locale) => {
    expect(catalogues[locale]['subscription.features.everythingInPro']).toBeUndefined()
  })
})
