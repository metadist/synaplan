import { describe, expect, it } from 'vitest'
import { getCostTier } from '@/composables/useModelCostTier'
import type { AIModel } from '@/types/ai-models'

function model(priceIn: number, priceOut: number, priceKnown?: boolean): AIModel {
  return {
    id: 1,
    service: 'OpenAICompatible',
    name: 'Test',
    tag: 'CHAT',
    providerId: 'test',
    quality: 1,
    rating: 1,
    priceIn,
    priceOut,
    description: null,
    isSystemModel: false,
    features: [],
    priceKnown,
  }
}

describe('getCostTier', () => {
  const peers = [model(2, 2), model(10, 10)]

  it('labels a published zero as free', () => {
    expect(getCostTier(model(0, 0, true), peers).tier).toBe('free')
  })

  it('labels a missing published price as unknown, not free', () => {
    expect(getCostTier(model(0, 0, false), peers).tier).toBe('unknown')
  })

  it('keeps a positive price on a cost tier', () => {
    expect(getCostTier(model(0.15, 0.6, true), peers).tier).not.toBe('free')
    expect(getCostTier(model(0.15, 0.6, true), peers).tier).not.toBe('unknown')
  })

  it('treats a missing flag as a known price, so Ollama stays free', () => {
    expect(getCostTier(model(0, 0), peers).tier).toBe('free')
  })

  it('badges image edits from the billed high price', () => {
    const rows: AIModel[] = [
      image('Flare', 0.01317, 0.05268),
      image('Sunburst', 0.01317, 0.05268),
      image('Lite', 0.0336, 0.0336),
      image('gpt-image-1.5', 0.034, 0.133),
      image('Flash', 0.039, 0.039),
      image('Banana 2', 0.067, 0.067),
      image('Pro', 0.134, 0.134),
    ]
    const tier = (name: string) =>
      getCostTier(
        rows.find((row) => row.name === name)!,
        rows,
        'PIC2PIC'
      ).tier

    expect(tier('Flare')).toBe('mid')
    expect(tier('Sunburst')).toBe('mid')
    expect(tier('Lite')).toBe('mid')
    expect(tier('Flash')).toBe('mid')
    expect(tier('Banana 2')).toBe('mid')
    expect(tier('gpt-image-1.5')).toBe('high')
    expect(tier('Pro')).toBe('high')
  })

  it('uses the text-to-image price when that capability is passed', () => {
    const rows: AIModel[] = [
      image('Flare', 0.01317, 0.05268, 0.04),
      image('Lite', 0.0336, 0.0336, 0.04),
      image('Flash', 0.039, 0.039, 0.04),
    ]

    expect(getCostTier(rows[0]!, rows, 'TEXT2PIC').tier).toBe('low')
    expect(getCostTier(rows[1]!, rows, 'TEXT2PIC').tier).toBe('mid')
    expect(getCostTier(rows[0]!, rows, 'PIC2PIC').tier).toBe('mid')
    expect(getCostTier(rows[0]!, rows).tier).toBe('mid')
  })

  it('compares an image row without capability prices by its price per image', () => {
    const cheap = image('Flare', 0.01317, 0.05268)
    const bare = priced('Bare', 0.2, 'image')

    expect(getCostTier(bare, [cheap, bare, cheap], 'PIC2PIC').tier).toBe('high')
  })

  it('does not compare an image model priced per token with prices per image', () => {
    const perToken = { ...image('Own', 40, 40), comparablePrice: { amount: 45, unit: '1M tokens' } }
    const rows = [image('A', 0.02, 0.02), image('B', 0.04, 0.04), perToken]

    expect(getCostTier(perToken, rows, 'TEXT2PIC').tier).toBe('mid')
  })

  it.each(['TEXT2PIC', 'PIC2PIC'])(
    'falls back to the listed prices for %s when a row has no capability prices',
    (capability) => {
      const rows: AIModel[] = [
        flatImage('Cheap', 0.01),
        flatImage('Middle', 0.04),
        flatImage('Dear', 0.2),
      ]

      expect(getCostTier(rows[0]!, rows, capability).tier).toBe('low')
      expect(getCostTier(rows[1]!, rows, capability).tier).toBe('mid')
      expect(getCostTier(rows[2]!, rows, capability).tier).toBe('high')
    }
  )

  it('labels speech recognition by the price per hour, whatever unit the catalog uses', () => {
    const rows = [
      priced('whisper-large-v3-turbo', 0.04, 'hour', { priceIn: 0.04 }),
      priced('Grok STT', 0.1, 'hour', { priceIn: 0.1 }),
      priced('whisper-large-v3', 0.111, 'hour', { priceIn: 0.111 }),
      priced('Muse Voice Transcribe', 0.18, 'hour', { priceIn: 0.18 }),
      priced('Scaleway Whisper Large v3', 0.198, 'hour', { priceIn: 0.0033 }),
      priced('Voxtral Mini Transcribe 3', 0.21, 'hour', { priceIn: 0.0035 }),
      priced('GPT Transcribe', 0.27, 'hour', { priceIn: 0.0045 }),
      priced('Gemini 3.5 Transcribe', 0.3, 'hour', { priceIn: 0.003, priceOut: 0.002 }),
      { ...model(0, 0, true), name: 'Whisper on this server', comparablePrice: null },
    ]

    expect(rows.map((row) => [row.name, getCostTier(row, rows).tier])).toEqual([
      ['whisper-large-v3-turbo', 'low'],
      ['Grok STT', 'mid'],
      ['whisper-large-v3', 'mid'],
      ['Muse Voice Transcribe', 'mid'],
      ['Scaleway Whisper Large v3', 'mid'],
      ['Voxtral Mini Transcribe 3', 'mid'],
      ['GPT Transcribe', 'mid'],
      ['Gemini 3.5 Transcribe', 'mid'],
      ['Whisper on this server', 'free'],
    ])
  })

  it('never compares a price per character with a price per token', () => {
    const perCharacter = [
      priced('Voice A', 3, '1M characters'),
      priced('Voice B', 13, '1M characters'),
      priced('Voice C', 15, '1M characters'),
    ]
    const withTokens = [...perCharacter, priced('Speech', 900, '1M tokens')]
    const tiers = (rows: AIModel[]) => perCharacter.map((row) => getCostTier(row, rows).tier)

    expect(tiers(perCharacter)).toEqual(['low', 'mid', 'mid'])
    expect(tiers(withTokens)).toEqual(tiers(perCharacter))
  })

  it('says unknown, not free, when the server names no price', () => {
    const row = { ...model(0, 0, false), comparablePrice: null }
    expect(getCostTier(row, [row, ...peers]).tier).toBe('unknown')
  })

  it('compares the listed prices of a server that names no comparable price', () => {
    const rows = [model(1, 1), model(2, 6), model(10, 30)]
    expect(rows.map((row) => getCostTier(row, rows).tier)).toEqual(['low', 'mid', 'high'])
  })
})

function priced(
  name: string,
  amount: number,
  unit: string,
  listed: Partial<AIModel> = {}
): AIModel {
  return { ...model(0, 0), name, comparablePrice: { amount, unit }, ...listed }
}

function image(name: string, textPrice: number, editPrice: number, flatPrice = textPrice): AIModel {
  return {
    id: name.length,
    service: 'OpenAI',
    name,
    tag: 'TEXT2PIC',
    providerId: name,
    quality: 1,
    rating: 1,
    priceIn: 0,
    priceOut: flatPrice,
    description: null,
    isSystemModel: false,
    features: ['pic2pic'],
    capabilityPrices: { TEXT2PIC: textPrice, PIC2PIC: editPrice },
  }
}

function flatImage(name: string, price: number): AIModel {
  const row = image(name, price, price)
  delete row.capabilityPrices
  return row
}
