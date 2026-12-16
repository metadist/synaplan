/**
 * What a seat can use: where the install holds its seats to the models of
 * their plan, the model picker of an EDU account lists no frontier model that
 * only PRO reaches, and lists nothing the picker of a PRO account does not.
 * Where the install holds no seat to a plan (the switch is off, or it sells
 * nothing) both pickers list the same models, and no seat card on the plan
 * page claims a model line.
 *
 * The spec follows the install: the plans answer says whether the rule acts,
 * by carrying `frontierModels` on a plan or not, and names the frontier
 * models each plan reaches. Nothing here can turn the switch on, because a
 * billing setting has no admin field; the PHPUnit test
 * `SeatModelEnforcementTest` holds the rule with the switch on.
 *
 * The seat cards are read only where the install runs billing and sells a
 * seat: without billing the plan page sends its visitor away, so there is no
 * card to read. Both are taken from the answers the page itself is given.
 *
 * Deterministic and provider-free (@ci): it reads lists and opens the picker
 * and never sends a message. It creates two accounts and deletes them again.
 */
import { randomBytes } from 'node:crypto'
import { request as playwrightRequest, type APIRequestContext } from '@playwright/test'
import { z } from 'zod'
import { test, expect, type Page } from '../test-setup'
import { deleteUser, getAuthHeaders, login, provisionUser } from '../helpers/auth'
import { selectors } from '../helpers/selectors'
import { CREDENTIALS } from '../config/credentials'
import { TIMEOUTS, getApiUrl } from '../config/config'

/** The model line of a seat card that names frontier models, and the one of a seat that reaches none. */
const FRONTIER_LINE = 'Frontier models:'
const OPEN_ONLY_LINE = 'Open models only'

/** How many frontier models a seat card names before it counts the rest. */
const NAMED_ON_CARD = 3

/**
 * Local contracts for the fields read here. The E2E suite must not import the
 * gitignored `src/generated/api-schemas.ts` (see provider-keys.spec.ts).
 */
const PlansSchema = z
  .object({
    plans: z.array(
      z
        .object({
          id: z.string(),
          seat: z.boolean().nullish(),
          frontierModels: z.array(z.string()).nullish(),
        })
        .passthrough()
    ),
  })
  .passthrough()

const RuntimeSchema = z
  .object({ billing: z.object({ enabled: z.boolean().nullish() }).passthrough().nullish() })
  .passthrough()

const ModelRowSchema = z
  .object({ id: z.number().int(), service: z.string(), name: z.string() })
  .passthrough()

const ModelsSchema = z
  .object({ models: z.record(z.string(), z.array(ModelRowSchema)) })
  .passthrough()

type Plan = z.infer<typeof PlansSchema>['plans'][number]
type ModelRow = z.infer<typeof ModelRowSchema>

async function plansOnSale(request: APIRequestContext): Promise<Plan[]> {
  const response = await request.get(`${getApiUrl()}/api/v1/subscription/plans`)
  expect(response.ok()).toBeTruthy()
  return PlansSchema.parse(await response.json()).plans
}

/** Whether the install runs billing, as the runtime config tells the app. */
async function billingEnabled(request: APIRequestContext): Promise<boolean> {
  const response = await request.get(`${getApiUrl()}/api/v1/config/runtime`)
  expect(response.ok()).toBeTruthy()
  return RuntimeSchema.parse(await response.json()).billing?.enabled === true
}

/** The rule acts on this install when the plans answer names frontier models for a plan. */
function ruleActs(plans: Plan[]): boolean {
  return plans.some((plan) => Array.isArray(plan.frontierModels))
}

/** The frontier models the plans answer gives a level, or null when it does not list that plan. */
function frontierOf(plans: Plan[], level: string): string[] | null {
  return plans.find((plan) => plan.id === level)?.frontierModels ?? null
}

/**
 * The chat models the picker of an account is given, without the rows of the
 * test provider, which the picker leaves out as well.
 */
async function chatModelsOf(
  request: APIRequestContext,
  credentials: { user: string; pass: string }
): Promise<ModelRow[]> {
  const headers = await getAuthHeaders(request, credentials)
  const response = await request.get(`${getApiUrl()}/api/v1/config/models`, { headers })
  expect(response.ok()).toBeTruthy()
  const chat = ModelsSchema.parse(await response.json()).models.CHAT ?? []
  return chat.filter((row) => row.service !== 'test')
}

const ascending = (a: number, b: number): number => a - b

/** The ids of the models the open picker offers, in ascending order. */
async function pickerModelIds(page: Page): Promise<number[]> {
  const options = page
    .locator('[data-testid="dropdown-model-panel"]')
    .locator('[data-testid^="btn-model-"]')
  const testIds = await options.evaluateAll((nodes) =>
    nodes.map((node) => node.getAttribute('data-testid') ?? '')
  )
  return testIds
    .map((testId) => /^btn-model-(-?\d+)$/.exec(testId)?.[1])
    .filter((id): id is string => id !== undefined)
    .map(Number)
    .sort(ascending)
}

/** Sign in as the account, open its picker, and wait until it lists what the API gave it. */
async function expectPickerLists(
  page: Page,
  credentials: { user: string; pass: string },
  rows: ModelRow[]
): Promise<void> {
  await login(page, credentials)
  await page.locator(selectors.chat.modelToggle).click()
  await expect(page.locator('[data-testid="dropdown-model-panel"]')).toBeVisible({
    timeout: TIMEOUTS.STANDARD,
  })
  await expect
    .poll(() => pickerModelIds(page), { timeout: TIMEOUTS.STANDARD })
    .toEqual(rows.map((row) => row.id).sort(ascending))
}

test.describe('@ci Seat models', () => {
  test('where the rule acts, the picker of an EDU account lists no frontier model that only PRO reaches', async ({
    page,
    request,
  }) => {
    const run = randomBytes(4).toString('hex')
    const edu = { user: `e2e-seat-edu-${run}@test.synaplan.com`, pass: `Edu-${run}-Pass1!` }
    const pro = { user: `e2e-seat-pro-${run}@test.synaplan.com`, pass: `Pro-${run}-Pass1!` }
    const adminApi = await playwrightRequest.newContext()

    try {
      await provisionUser(adminApi, { email: edu.user, password: edu.pass, level: 'EDU' })
      await provisionUser(adminApi, { email: pro.user, password: pro.pass, level: 'PRO' })

      const plans = await plansOnSale(request)
      const acts = ruleActs(plans)
      const eduRows = await chatModelsOf(request, edu)
      const proRows = await chatModelsOf(request, pro)
      const eduIds = eduRows.map((row) => row.id).sort(ascending)
      const proIds = proRows.map((row) => row.id).sort(ascending)

      // Without a model to list, neither state below says anything.
      expect(proIds.length, 'chat models in the picker of a PRO account').toBeGreaterThan(0)

      if (acts) {
        // A seat adds to the one below it: EDU reaches nothing PRO does not.
        expect(eduIds.filter((id) => !proIds.includes(id))).toEqual([])

        const eduFrontier = frontierOf(plans, 'EDU')
        const proFrontier = frontierOf(plans, 'PRO')
        if (eduFrontier && proFrontier) {
          expect(
            eduFrontier.filter((name) => !proFrontier.includes(name)),
            'frontier models of EDU that PRO does not reach'
          ).toEqual([])
          const proOnly = proFrontier.filter((name) => !eduFrontier.includes(name))
          expect(
            eduRows.filter((row) => proOnly.includes(row.name)).map((row) => row.name),
            'frontier models only PRO reaches, in the picker of an EDU account'
          ).toEqual([])
        }
      } else {
        expect(eduIds, 'both seats list the same models while no rule acts').toEqual(proIds)
      }

      await expectPickerLists(page, edu, eduRows)
      await expectPickerLists(page, pro, proRows)
    } finally {
      await deleteUser(adminApi, edu.user, CREDENTIALS.getAdminCredentials())
      await deleteUser(adminApi, pro.user, CREDENTIALS.getAdminCredentials())
      await adminApi.dispose()
    }
  })

  test('a seat card names the models it reaches only where the rule acts', async ({ page }) => {
    // Asked through the session of the page, so these are the answers the plan page is given.
    test.skip(
      !(await billingEnabled(page.request)),
      'This install runs no billing, so the plan page sends its visitor away.'
    )
    const seats = (await plansOnSale(page.request)).filter((plan) => plan.seat === true)
    test.skip(seats.length === 0, 'This install sells no seat, so the plan page has no seat card.')

    await page.goto('/subscription')
    await expect(page.locator(selectors.subscription.cardPlan).first()).toBeVisible({
      timeout: TIMEOUTS.STANDARD,
    })

    for (const seat of seats) {
      const card = page.locator(`[data-testid="card-plan"][data-plan-id="${seat.id}"]`)
      await expect(card).toBeVisible({ timeout: TIMEOUTS.STANDARD })
      const names = seat.frontierModels

      if (!names) {
        await expect(card).not.toContainText(FRONTIER_LINE)
        await expect(card).not.toContainText(OPEN_ONLY_LINE)
      } else if (names.length === 0) {
        await expect(card).toContainText(OPEN_ONLY_LINE)
        await expect(card).not.toContainText(FRONTIER_LINE)
      } else {
        await expect(card).toContainText(FRONTIER_LINE)
        for (const name of names.slice(0, NAMED_ON_CARD)) {
          await expect(card).toContainText(name)
        }
        if (names.length > NAMED_ON_CARD) {
          await expect(card).toContainText(`${names.length - NAMED_ON_CARD} more`)
        }
      }
    }
  })
})
