import { describe, expect, it } from 'vitest'
import { GetApiConfigModelsListResponseSchema } from '@/generated/api-schemas'

const row = {
  id: 1,
  service: 'Groq',
  name: 'Llama',
  providerId: 'llama',
  quality: 8,
  rating: 1,
  tag: 'chat',
  isSystemModel: false,
  features: [],
  available: true,
  priceIn: 0,
  priceOut: 0,
  priceKnown: true,
}

describe('model list schema', () => {
  it('accepts a model row without an endpoint', () => {
    const result = GetApiConfigModelsListResponseSchema.safeParse({ models: { CHAT: [row] } })
    expect(result.success).toBe(true)
  })

  it('keeps the endpoint of an OpenAI-compatible model', () => {
    const parsed = GetApiConfigModelsListResponseSchema.parse({
      models: { CHAT: [{ ...row, id: 400, endpoint: 'synaplan-demo' }] },
    })
    expect(parsed.models?.CHAT?.[0]?.endpoint).toBe('synaplan-demo')
  })

  it('reads the comparable price as an amount with its unit, or null', () => {
    const accepts = (comparablePrice: unknown) =>
      GetApiConfigModelsListResponseSchema.safeParse({
        models: { CHAT: [{ ...row, comparablePrice }] },
      }).success

    expect(accepts({ amount: 0.75, unit: '1M tokens' })).toBe(true)
    expect(accepts(null)).toBe(true)
    expect(accepts({ amount: 0.75 })).toBe(false)
    expect(accepts(0.75)).toBe(false)
  })
})
