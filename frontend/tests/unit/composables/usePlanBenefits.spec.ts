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
 * They also hold the model line of a seat. It follows `modelClasses` of the
 * plans answer, the classes of model the seat may use on this install, and
 * not the name of the seat. An answer without them prints no model line.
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

type ModelClass = 'basic' | 'regular' | 'frontier'

const EVERYDAY = 'Everyday models'
const ALL_ROUNDERS = 'Adds the strong all-rounders'
const FRONTIER = 'Adds the frontier models'
const MODEL_LINES = [EVERYDAY, ALL_ROUNDERS, FRONTIER]

/** The plans the server calls a seat, as `AccountLevel::isSeat()` answers. */
const SEATS = ['EDU', 'CORE', 'PRO']

function plan(
  id: string,
  includedBudget: number | null = null,
  modelClasses?: ModelClass[] | null,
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
    ...(modelClasses === undefined ? {} : { modelClasses }),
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

    const core = plan('CORE', 10, ['basic', 'regular'])

    expect(planBenefits(core)).toEqual([
      '€10.00 of usage included every month',
      ALL_ROUNDERS,
      'API keys',
    ])

    await loadAutoReload()
    expect(planBenefits(core)).toEqual([
      '€10.00 of usage included every month',
      'Reloads itself when the usage is used up',
      ALL_ROUNDERS,
      'API keys',
    ])
  })

  it('takes the model line of a seat from the highest class the plans answer gives it', () => {
    const { planBenefits } = usePlanBenefits()

    expect(planBenefits(plan('EDU', 3, ['basic']))).toContain(EVERYDAY)
    expect(planBenefits(plan('CORE', 10, ['basic', 'regular']))).toContain(ALL_ROUNDERS)
    expect(planBenefits(plan('PRO', 20, ['basic', 'regular', 'frontier']))).toContain(FRONTIER)
    // The highest class decides, in whatever order the answer lists them.
    expect(planBenefits(plan('PRO', 20, ['frontier', 'basic']))).toContain(FRONTIER)
    expect(planBenefits(plan('CORE', 10, ['regular']))).toContain(ALL_ROUNDERS)
  })

  it('does not say "Everyday models" on an EDU seat the install lets use the regular class', () => {
    const { planBenefits } = usePlanBenefits()

    const lines = planBenefits(plan('EDU', 3, ['basic', 'regular']))

    expect(lines).toContain(ALL_ROUNDERS)
    expect(lines).not.toContain(EVERYDAY)
    expect(lines.filter((line) => MODEL_LINES.includes(line))).toHaveLength(1)
  })

  it.each([
    ['says nothing', undefined],
    ['says null', null],
    ['gives an empty list', []],
  ] as const)('prints no model line when the plans answer %s', (_, modelClasses) => {
    const { planBenefits } = usePlanBenefits()

    for (const seat of SEATS) {
      const lines = planBenefits(plan(seat, 3, modelClasses ? [...modelClasses] : modelClasses))

      expect(lines).toEqual(['€3.00 of usage included every month', 'API keys'])
    }
  })

  it('gives a seat one line only: a class it does not know prints none', () => {
    const { planBenefits } = usePlanBenefits()
    const unknown = { ...plan('EDU', 3), modelClasses: ['premium'] as unknown as ModelClass[] }

    expect(planBenefits(unknown)).toEqual(['€3.00 of usage included every month', 'API keys'])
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
    expect(planBenefits(plan('EDU', 3, ['basic']))).toEqual([
      '€3.00 of usage included every month',
      EVERYDAY,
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

  it('leaves the lines of Team as they are when the answer gives it every class', () => {
    const { planBenefits } = usePlanBenefits()
    const team = planBenefits(plan('TEAM', null, ['basic', 'regular', 'frontier']))

    expect(team).toEqual(planBenefits(plan('TEAM')))
    expect(team.filter((line) => MODEL_LINES.includes(line))).toEqual([])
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
    const seatLines = ['€3.00 of usage included every month', EVERYDAY, 'API keys']

    // A seat this build has never heard of lists what it includes.
    expect(planBenefits({ ...plan('STUDIO', 3, ['basic']), seat: true })).toEqual(seatLines)
    // A plan the answer does not call a seat gets no seat line, whatever its code.
    expect(planBenefits({ ...plan('EDU', 3, ['basic']), seat: false })).toEqual(['from the server'])
    // An older server says nothing: the list it sends is printed.
    const older = { ...plan('EDU', 3, ['basic']), seat: undefined }
    expect(planBenefits(older)).toEqual(['from the server'])
  })
})
