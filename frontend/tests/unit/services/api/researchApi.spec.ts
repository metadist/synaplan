import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const { httpClient } = vi.hoisted(() => ({ httpClient: vi.fn() }))
vi.mock('@/services/api/httpClient', () => ({ httpClient }))

import { startResearch } from '@/services/api/researchApi'

const START = {
  question: 'What changed?',
  depth: 'quick' as const,
  chat_id: 7,
  sources: { web: true, knowledge: false },
}

/** The pattern the server accepts (`ResearchController::start`). */
const ACCEPTED_KEY = /^[A-Za-z0-9._:-]{1,64}$/

const sentKeys = (): string[] =>
  httpClient.mock.calls.map(([, options]) => options.headers['Idempotency-Key'])

describe('startResearch', () => {
  const original = Object.getOwnPropertyDescriptor(crypto, 'randomUUID')

  beforeEach(() => {
    httpClient.mockReset().mockResolvedValue({ id: 'rr_0123456789abcdef' })
  })

  afterEach(() => {
    if (original) Object.defineProperty(crypto, 'randomUUID', original)
    else Reflect.deleteProperty(crypto, 'randomUUID')
  })

  it('sends a new key with every start', async () => {
    await startResearch(START)
    await startResearch(START)

    const keys = sentKeys()
    expect(new Set(keys).size).toBe(2)
    for (const key of keys) expect(key).toMatch(ACCEPTED_KEY)
  })

  it('starts on a page without randomUUID (plain http on a LAN address)', async () => {
    Object.defineProperty(crypto, 'randomUUID', { value: undefined, configurable: true })

    await startResearch(START)

    expect(sentKeys()[0]).toMatch(ACCEPTED_KEY)
  })
})
