import { request as playwrightRequest, expect, type APIRequestContext } from '@playwright/test'
import { getApiUrl } from '../config/config'
import { CREDENTIALS } from '../config/credentials'
import { loginViaApi } from './auth'
import { DEFAULTS_PATH } from './model-defaults'

/**
 * A research run needs a model with an id above 0 for each of its jobs, and
 * the seeded test model has id -1. While a research spec runs, the member's
 * chat and sorting go to a second row of the same test model, bound to the
 * member only and offered in no model menu. ModelSeeder::RESEARCH_TEST_MODEL
 * seeds it in the test environment only, at a fixed id far above the catalog
 * range, so no run creates a model row.
 */
export type ResearchModel = {
  id: number
  previous: { CHAT: number | null; SORT: number | null }
}

const ADMIN_MODELS_PATH = '/api/v1/admin/models'
/** ModelSeeder::RESEARCH_TEST_MODEL */
const RESEARCH_MODEL_ID = 900001

type AdminModel = { id: number; providerId: string }

async function researchModelId(): Promise<number> {
  const admin = await playwrightRequest.newContext()
  try {
    const headers = { Cookie: await loginViaApi(admin, CREDENTIALS.getAdminCredentials()) }
    const listed = await admin.get(`${getApiUrl()}${ADMIN_MODELS_PATH}`, { headers })
    expect(listed.ok(), `GET ${ADMIN_MODELS_PATH}: ${listed.status()}`).toBeTruthy()
    const models = ((await listed.json()) as { models: AdminModel[] }).models
    const seeded = models.find((model) => model.id === RESEARCH_MODEL_ID)
    expect(
      seeded?.providerId,
      'ModelSeeder seeds the research test model in APP_ENV=test only: run this spec on the test stack'
    ).toBe('test-model-research')
    return RESEARCH_MODEL_ID
  } finally {
    await admin.dispose()
  }
}

/** `member` is the worker's own `request` fixture, signed in as the member. */
export async function bindResearchModel(member: APIRequestContext): Promise<ResearchModel> {
  const before = await member.get(`${getApiUrl()}${DEFAULTS_PATH}`)
  expect(before.ok(), `GET ${DEFAULTS_PATH}: ${before.status()}`).toBeTruthy()
  const defaults = ((await before.json()) as { defaults?: Record<string, number | null> }).defaults
  const previous = { CHAT: defaults?.CHAT ?? null, SORT: defaults?.SORT ?? null }

  const id = await researchModelId()

  const saved = await member.post(`${getApiUrl()}${DEFAULTS_PATH}`, {
    data: { defaults: { CHAT: id, SORT: id }, global: false },
  })
  expect(saved.ok(), await saved.text()).toBeTruthy()
  const applied = ((await saved.json()) as { defaults?: Record<string, number | null> }).defaults
  expect(applied?.CHAT).toBe(id)
  expect(applied?.SORT).toBe(id)

  return { id, previous }
}

/** Gives the member back the chat and sorting models it had. */
export async function unbindResearchModel(
  member: APIRequestContext,
  model: ResearchModel
): Promise<void> {
  const restore = Object.fromEntries(Object.entries(model.previous).filter(([, id]) => id !== null))
  if (Object.keys(restore).length === 0) return
  const saved = await member.post(`${getApiUrl()}${DEFAULTS_PATH}`, {
    data: { defaults: restore, global: false },
  })
  expect(saved.ok(), await saved.text()).toBeTruthy()
}
