import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises } from '@vue/test-utils'
import { i18n } from '@/i18n'

/**
 * The lines of a plan card, apart from the page that shows them.
 *
 * The pages cover what a signed-in person on the web reads. These cases hold
 * the two the pages do not reach: a guest and the native app never ask for
 * the reload settings, which only a signed-in web session may read.
 *
 * They also hold the model line of a seat. It follows `frontierModels` of
 * the plans answer, the frontier models the seat reaches on this install,
 * and not the name of the seat. An answer without them prints no model
 * line.
 */

const session = vi.hoisted(() => ({ user: null as { level: string } | null, native: false }))
const getReload = vi.hoisted(() => vi.fn())

vi.mock('@/services/api/subscriptionApi', () => ({
  subscriptionApi: { getReload },
}))

vi.mock('@/stores/auth', () => ({
  useAuthStore: () => ({ user: session.user }),
}))

vi.mock('@/services/api/nativeRuntime', () => ({
  isNativeApp: () => session.native,
}))

// The composable reads `useI18n()`, which needs a component around it. The
// global instance stands in: it is the one every component gets.
vi.mock('vue-i18n', async (importOriginal) => {
  const actual = await importOriginal<typeof import('vue-i18n')>()
  return { ...actual, useI18n: () => i18n.global }
})

import { usePlanBenefits } from '@/composables/usePlanBenefits'

const EDU_MODELS = ['GPT-6 Luna', 'Claude Haiku 5.5', 'Gemini 3.8 Flash']
const CORE_MODELS = ['GPT-6.2 Sol', 'Claude Sonnet 5.5', 'Gemini 4 Neon', 'Grok 4.7', ...EDU_MODELS]
const EDU_LINE = 'Frontier models: GPT-6 Luna, Claude Haiku 5.5, and Gemini 3.8 Flash'
const CORE_LINE = 'Frontier models: GPT-6.2 Sol, Claude Sonnet 5.5, Gemini 4 Neon, and 4 more'
const isModelLine = (line: string) =>
  line.startsWith('Frontier models') || line === 'Open models only'

/** The plans the server calls a seat, as `AccountLevel::isSeat()` answers. */
const SEATS = ['EDU', 'CORE', 'PRO']

function plan(
  id: string,
  includedBudget: number | null = null,
  frontierModels?: string[] | null,
  currency = 'EUR'
) {
  return {
    id,
    name: id,
    seat: SEATS.includes(id),
    stripePriceId: null,
    price: 10,
    appPrice: 12.99,
    currency,
    interval: 'month',
    includedBudget,
    features: ['from the server'],
    // Left out of the answer when the case gives none, as an older server does.
    ...(frontierModels === undefined ? {} : { frontierModels }),
  }
}

describe('usePlanBenefits', () => {
  beforeEach(() => {
    i18n.global.locale.value = 'en'
    session.user = { level: 'NEW' }
    session.native = false
    getReload.mockReset().mockResolvedValue({ auto_available: true })
  })

  it('lists a seat: its usage, its models, API keys, and the reload once it is known to be on', async () => {
    const { planBenefits, loadAutoReload } = usePlanBenefits()

    const core = plan('CORE', 10, CORE_MODELS)

    expect(planBenefits(core)).toEqual([
      '€10.00 of usage included every month',
      CORE_LINE,
      'API keys',
    ])

    await loadAutoReload()
    expect(planBenefits(core)).toEqual([
      '€10.00 of usage included every month',
      'Reloads itself when the usage is used up',
      CORE_LINE,
      'API keys',
    ])
  })

  it('names the first three frontier models of a seat and counts the rest', () => {
    const { planBenefits } = usePlanBenefits()

    expect(planBenefits(plan('EDU', 3, EDU_MODELS))).toContain(EDU_LINE)
    expect(planBenefits(plan('CORE', 10, CORE_MODELS))).toContain(CORE_LINE)
    expect(planBenefits(plan('PRO', 20, ['Claude Opus 5.5']))).toContain(
      'Frontier models: Claude Opus 5.5'
    )
  })

  it('lists the models the way the language of the page does', () => {
    i18n.global.locale.value = 'de'
    const { planBenefits } = usePlanBenefits()

    expect(planBenefits(plan('CORE', 10, CORE_MODELS))).toContain(
      'Frontier-Modelle: GPT-6.2 Sol, Claude Sonnet 5.5, Gemini 4 Neon und 4 weitere'
    )
  })

  it('says a seat has open models only when it reaches no frontier model', () => {
    const { planBenefits } = usePlanBenefits()

    expect(planBenefits(plan('EDU', 3, []))).toEqual([
      '€3.00 of usage included every month',
      'Open models only',
      'API keys',
    ])
  })

  it.each([
    ['says nothing', undefined],
    ['says null', null],
  ] as const)('prints no model line when the plans answer %s', (_, frontierModels) => {
    const { planBenefits } = usePlanBenefits()

    for (const seat of SEATS) {
      const lines = planBenefits(plan(seat, 3, frontierModels))

      expect(lines).toEqual(['€3.00 of usage included every month', 'API keys'])
    }
  })

  it('names the included usage in euros when the price is set in another currency', () => {
    const { planBenefits } = usePlanBenefits()

    // The usage budget is counted in euros; only the price follows `currency`.
    expect(planBenefits(plan('CORE', 10, undefined, 'USD'))[0]).toBe(
      '€10.00 of usage included every month'
    )
  })

  it('promises no reload on a seat without a usage limit, even where reloads are on', async () => {
    const { planBenefits, loadAutoReload } = usePlanBenefits()
    await loadAutoReload()

    // 0 is a seat without a usage limit, null a plan with no row yet.
    for (const unlimited of [plan('CORE', 0), plan('PRO', null)]) {
      expect(planBenefits(unlimited)).not.toContain('Reloads itself when the usage is used up')
    }
    expect(planBenefits(plan('EDU', 3))).toContain('Reloads itself when the usage is used up')
  })

  it('does not ask a guest for the reload settings, and shows no reload line', async () => {
    session.user = null
    const { planBenefits, loadAutoReload } = usePlanBenefits()
    await loadAutoReload()
    await flushPromises()

    expect(getReload).not.toHaveBeenCalled()
    expect(planBenefits(plan('EDU', 3))).not.toContain('Reloads itself when the usage is used up')
  })

  it('does not ask inside the native app, where a store sells the plan', async () => {
    session.native = true
    const { planBenefits, loadAutoReload } = usePlanBenefits()
    await loadAutoReload()

    expect(getReload).not.toHaveBeenCalled()
    expect(planBenefits(plan('EDU', 3, EDU_MODELS))).toEqual([
      '€3.00 of usage included every month',
      EDU_LINE,
      'API keys',
    ])
  })

  it('keeps the lines of Team and Business, without a reload', async () => {
    const { planBenefits, loadAutoReload } = usePlanBenefits()
    await loadAutoReload()

    expect(planBenefits(plan('TEAM'))).toEqual([
      'Advanced AI models',
      'Priority support',
      'API access',
      '40× more usage than the free plan',
      'Team collaboration',
      'Custom prompts',
    ])
    expect(planBenefits(plan('BUSINESS'))[0]).toBe('Everything in Team')
  })

  it('leaves the lines of Team as they are when the answer names its frontier models', () => {
    const { planBenefits } = usePlanBenefits()
    const team = planBenefits(plan('TEAM', null, CORE_MODELS))

    expect(team).toEqual(planBenefits(plan('TEAM')))
    expect(team.filter(isModelLine)).toEqual([])
  })

  it('gives the list of the server for a plan it has no lines for', () => {
    const { planBenefits } = usePlanBenefits()

    expect(planBenefits(plan('STUDIO'))).toEqual(['from the server'])
  })

  it('keeps the lines of the Pro plan of before for Legacy Pro, which the app sells', () => {
    const { planBenefits } = usePlanBenefits()

    expect(planBenefits(plan('LPRO'))).toEqual([
      '15× more usage than the free plan',
      'Advanced AI models',
      'Priority support',
      'API access',
    ])
  })

  it('takes "this plan is a seat" from the plans answer, not from the code of the plan', () => {
    const { planBenefits } = usePlanBenefits()
    const seatLines = ['€3.00 of usage included every month', EDU_LINE, 'API keys']

    // A seat this build has never heard of lists what it includes.
    expect(planBenefits({ ...plan('STUDIO', 3, EDU_MODELS), seat: true })).toEqual(seatLines)
    // A plan the answer does not call a seat gets no seat line, whatever its code.
    expect(planBenefits({ ...plan('EDU', 3, EDU_MODELS), seat: false })).toEqual([
      'from the server',
    ])
    // An older server says nothing: the list it sends is printed.
    const older = { ...plan('EDU', 3, EDU_MODELS), seat: undefined }
    expect(planBenefits(older)).toEqual(['from the server'])
  })
})
