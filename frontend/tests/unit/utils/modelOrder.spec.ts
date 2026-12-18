import { describe, expect, it } from 'vitest'
import { compareProviderThenName, groupByProvider, sortByProvider } from '@/utils/modelOrder'

const models = [
  { service: 'Google', name: 'Gemini 2.5 Pro' },
  { service: 'OpenAI', name: 'GPT-5' },
  { service: 'google', name: 'Gemini 2.5 Flash' },
  { service: 'Anthropic', name: 'Claude Sonnet' },
  { service: 'Google', name: 'Gemini 10 Pro' },
]

describe('modelOrder', () => {
  it('sorts by provider, then by name with numbers in natural order', () => {
    expect(sortByProvider(models).map((m) => `${m.service}/${m.name}`)).toEqual([
      'Anthropic/Claude Sonnet',
      'google/Gemini 2.5 Flash',
      'Google/Gemini 2.5 Pro',
      'Google/Gemini 10 Pro',
      'OpenAI/GPT-5',
    ])
  })

  it('leaves the input untouched', () => {
    const before = models.map((m) => m.name)
    sortByProvider(models)
    expect(models.map((m) => m.name)).toEqual(before)
  })

  it('puts every model of one provider in one group, whatever the casing', () => {
    const groups = groupByProvider(models)
    expect(groups.map((g) => [g.service, g.models.length])).toEqual([
      ['Anthropic', 1],
      ['google', 3],
      ['OpenAI', 1],
    ])
  })

  it('returns no groups for no models', () => {
    expect(groupByProvider([])).toEqual([])
    expect(compareProviderThenName(models[0], models[0])).toBe(0)
  })
})
