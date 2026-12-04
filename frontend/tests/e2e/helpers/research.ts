import { request as playwrightRequest, expect, type APIRequestContext } from '@playwright/test'
import { getApiUrl } from '../config/config'
import { CREDENTIALS } from '../config/credentials'
import { loginViaApi } from './auth'
import { DEFAULTS_PATH } from './model-defaults'

/**
 * A research run needs a model with an id above 0 for each of its jobs, and
 * the seeded test model has id -1. While a research spec runs, the member's
 * chat and sorting go to a second row of the same test model, bound to the
 * member only and offered in no model menu. The row is found or created once
 * and then kept: usage rows point at a model that answered, so it cannot be
 * deleted afterwards.
 */
export type ResearchModel = {
  id: number
  previous: { CHAT: number | null; SORT: number | null }
}

const ADMIN_MODELS_PATH = '/api/v1/admin/models'
const RESEARCH_MODEL = {
  service: 'test',
  tag: 'chat',
  providerId: 'test-model-research',
  name: 'test-model-research',
  selectable: 0,
}

type AdminModel = { id: number; service: string; tag: string; providerId: string }

async function researchModelId(): Promise<number> {
  const admin = await playwrightRequest.newContext()
  try {
    const headers = { Cookie: await loginViaApi(admin, CREDENTIALS.getAdminCredentials()) }
    const listed = await admin.get(`${getApiUrl()}${ADMIN_MODELS_PATH}`, { headers })
    expect(listed.ok(), `GET ${ADMIN_MODELS_PATH}: ${listed.status()}`).toBeTruthy()
    const models = ((await listed.json()) as { models: AdminModel[] }).models
    const kept = models.find(
      (model) =>
        model.service === RESEARCH_MODEL.service &&
        model.tag === RESEARCH_MODEL.tag &&
        model.providerId === RESEARCH_MODEL.providerId
    )
    if (kept) return kept.id
    const created = await admin.post(`${getApiUrl()}${ADMIN_MODELS_PATH}`, {
      headers,
      data: RESEARCH_MODEL,
    })
    expect(created.status(), await created.text()).toBe(201)
    return ((await created.json()) as { model: AdminModel }).model.id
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

/**
 * Research on or off for the whole installation, through the admin API.
 * Only a safety net for a test that switched it in the UI and then failed.
 */
export async function setResearchEnabled(enabled: boolean): Promise<void> {
  const admin = await playwrightRequest.newContext()
  try {
    const headers = { Cookie: await loginViaApi(admin, CREDENTIALS.getAdminCredentials()) }
    const saved = await admin.put(`${getApiUrl()}/api/v1/admin/research`, {
      headers,
      data: { enabled },
    })
    expect(saved.ok(), await saved.text()).toBeTruthy()
  } finally {
    await admin.dispose()
  }
}
