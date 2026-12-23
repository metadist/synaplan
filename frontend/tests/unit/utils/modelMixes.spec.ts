import { describe, it, expect } from 'vitest'
import type { AIModel, Capability } from '@/types/ai-models'
import { isModelMixId, resolveModelMix, resolveModelMixes, MODEL_MIXES } from '@/utils/modelMixes'

// The resolver turns provider-family presets into concrete model BIDs for
// THIS installation. Everything user-visible hangs off it: the subtitle under
// each mix name, the grayed-out state of a mix the server cannot serve, and
// the exact defaults written when a mix is applied. BIDs are install-local,
// so all matching goes through service + providerId.

const model = (
  overrides: Partial<AIModel> & Pick<AIModel, 'id' | 'service' | 'name'>
): AIModel => ({
  tag: 'chat',
  providerId: '',
  quality: 1,
  rating: 1,
  priceIn: 0,
  priceOut: 0,
  description: null,
  isSystemModel: false,
  features: [],
  ...overrides,
})

const mixDefinition = (
  id: 'demo' | 'openai' | 'anthropic' | 'google' | 'xai' | 'a2agent' | 'europe' | 'default'
) => {
  const definition = MODEL_MIXES.find((mix) => mix.id === id)
  if (!definition) throw new Error(`mix ${id} missing`)
  return definition
}

describe('resolveModelMix', () => {
  it('picks the first candidate the installation serves', () => {
    const models: Partial<Record<Capability, AIModel[]>> = {
      CHAT: [
        model({ id: 439, service: 'OpenAI', providerId: 'gpt-6.2-sol', name: 'GPT-6.2 Sol' }),
        model({ id: 381, service: 'OpenAI', providerId: 'gpt-6.1-sol', name: 'GPT-6.1 Sol' }),
      ],
    }

    const resolved = resolveModelMix(mixDefinition('openai'), models)

    expect(resolved.defaults.CHAT).toBe(439)
    expect(resolved.available).toBe(true)
  })

  it('falls back to a later candidate when the first is not offered', () => {
    const models: Partial<Record<Capability, AIModel[]>> = {
      CHAT: [model({ id: 381, service: 'OpenAI', providerId: 'gpt-6.1-sol', name: 'GPT-6.1 Sol' })],
    }

    const resolved = resolveModelMix(mixDefinition('openai'), models)

    expect(resolved.defaults.CHAT).toBe(381)
  })

  it('never resolves a model the backend marked unavailable', () => {
    const models: Partial<Record<Capability, AIModel[]>> = {
      CHAT: [
        model({
          id: 439,
          service: 'OpenAI',
          providerId: 'gpt-6.2-sol',
          name: 'GPT-6.2 Sol',
          available: false,
        }),
        model({ id: 381, service: 'OpenAI', providerId: 'gpt-6.1-sol', name: 'GPT-6.1 Sol' }),
      ],
    }

    const resolved = resolveModelMix(mixDefinition('openai'), models)

    expect(resolved.defaults.CHAT).toBe(381)
  })

  it('leaves capabilities the provider family cannot cover unset', () => {
    // Anthropic has no image/video/sound models — the mix must not write
    // those slots, so the user keeps whatever was configured before.
    const models: Partial<Record<Capability, AIModel[]>> = {
      CHAT: [
        model({
          id: 240,
          service: 'Anthropic',
          providerId: 'claude-fable-5',
          name: 'Claude Fable 5',
        }),
      ],
      TEXT2PIC: [
        model({
          id: 190,
          service: 'Google',
          providerId: 'gemini-3.1-flash-image-preview',
          name: 'Nano Banana 2',
        }),
      ],
    }

    const resolved = resolveModelMix(mixDefinition('anthropic'), models)

    expect(resolved.defaults.CHAT).toBe(240)
    expect(resolved.defaults.TEXT2PIC).toBeUndefined()
  })

  it('keeps the shipped GPT Image 2.5 Flare default ahead of GPT Image 2.6 Flare', () => {
    const flare = model({
      id: 348,
      service: 'OpenAI',
      providerId: 'gpt-image-2.5-flare',
      name: 'GPT Image 2.5 Flare',
    })
    const flare26 = model({
      id: 457,
      service: 'OpenAI',
      providerId: 'gpt-image-2.6-flare',
      name: 'GPT Image 2.6 Flare',
    })
    const models: Partial<Record<Capability, AIModel[]>> = {
      TEXT2PIC: [flare26, flare],
      PIC2PIC: [flare26, flare],
    }

    const resolved = resolveModelMix(mixDefinition('openai'), models)

    expect(resolved.defaults.TEXT2PIC).toBe(348)
    expect(resolved.defaults.PIC2PIC).toBe(348)
  })

  it('falls back to GPT Image 2.6 Flare and leaves the sound slot alone', () => {
    const models: Partial<Record<Capability, AIModel[]>> = {
      TEXT2PIC: [
        model({
          id: 457,
          service: 'OpenAI',
          providerId: 'gpt-image-2.6-flare',
          name: 'GPT Image 2.6 Flare',
        }),
      ],
      TEXT2SOUND: [
        model({
          id: 37,
          service: 'Google',
          providerId: 'gemini-2.5-flash-preview-tts',
          name: 'Gemini TTS',
        }),
      ],
    }

    const resolved = resolveModelMix(mixDefinition('openai'), models)

    expect(resolved.defaults.TEXT2PIC).toBe(457)
    expect(resolved.defaults.TEXT2SOUND).toBeUndefined()
  })

  it('prefers GPT-6.3 Astra over GPT-6.2 Astra for chat, analysis and vision', () => {
    const models: Partial<Record<Capability, AIModel[]>> = {
      CHAT: [
        model({ id: 437, service: 'OpenAI', providerId: 'gpt-6.2-astra', name: 'GPT-6.2 Astra' }),
        model({ id: 467, service: 'OpenAI', providerId: 'gpt-6.3-astra', name: 'GPT-6.3 Astra' }),
      ],
      PIC2TEXT: [
        model({
          id: 438,
          service: 'OpenAI',
          providerId: 'gpt-6.2-astra',
          name: 'GPT-6.2 Astra (Vision)',
        }),
        model({
          id: 468,
          service: 'OpenAI',
          providerId: 'gpt-6.3-astra',
          name: 'GPT-6.3 Astra (Vision)',
        }),
      ],
    }

    const resolved = resolveModelMix(mixDefinition('openai'), models)

    expect(resolved.defaults.CHAT).toBe(467)
    expect(resolved.defaults.PIC2TEXT).toBe(468)
  })

  it('prefers GPT-6 Astra over GPT-6.2 Sol when the installation serves both', () => {
    const models: Partial<Record<Capability, AIModel[]>> = {
      CHAT: [
        model({ id: 439, service: 'OpenAI', providerId: 'gpt-6.2-sol', name: 'GPT-6.2 Sol' }),
        model({ id: 340, service: 'OpenAI', providerId: 'gpt-6-astra', name: 'GPT-6 Astra' }),
      ],
    }

    const resolved = resolveModelMix(mixDefinition('openai'), models)

    expect(resolved.defaults.CHAT).toBe(340)
  })

  it('prefers Claude Fable 5.2 over Fable 5.1 when the installation serves both', () => {
    const models: Partial<Record<Capability, AIModel[]>> = {
      CHAT: [
        model({
          id: 338,
          service: 'Anthropic',
          providerId: 'claude-fable-5-1',
          name: 'Claude Fable 5.1',
        }),
        model({
          id: 431,
          service: 'Anthropic',
          providerId: 'claude-fable-5-2',
          name: 'Claude Fable 5.2',
        }),
      ],
    }

    const resolved = resolveModelMix(mixDefinition('anthropic'), models)

    expect(resolved.defaults.CHAT).toBe(431)
  })

  it('prefers Claude Fable 5.1 over Fable 5 when the installation serves both', () => {
    const models: Partial<Record<Capability, AIModel[]>> = {
      CHAT: [
        model({
          id: 240,
          service: 'Anthropic',
          providerId: 'claude-fable-5',
          name: 'Claude Fable 5',
        }),
        model({
          id: 338,
          service: 'Anthropic',
          providerId: 'claude-fable-5-1',
          name: 'Claude Fable 5.1',
        }),
      ],
    }

    const resolved = resolveModelMix(mixDefinition('anthropic'), models)

    expect(resolved.defaults.CHAT).toBe(338)
  })

  it('prefers Claude Sonnet 5.6 over Sonnet 5.5 when no Fable model is served', () => {
    const models: Partial<Record<Capability, AIModel[]>> = {
      CHAT: [
        model({
          id: 379,
          service: 'Anthropic',
          providerId: 'claude-sonnet-5-5',
          name: 'Claude Sonnet 5.5',
        }),
        model({
          id: 481,
          service: 'Anthropic',
          providerId: 'claude-sonnet-5-6',
          name: 'Claude Sonnet 5.6',
        }),
      ],
    }

    const resolved = resolveModelMix(mixDefinition('anthropic'), models)

    expect(resolved.defaults.CHAT).toBe(481)
  })

  it('marks a mix without a resolvable chat model as unavailable', () => {
    const resolved = resolveModelMix(mixDefinition('europe'), {
      CHAT: [model({ id: 439, service: 'OpenAI', providerId: 'gpt-6.2-sol', name: 'GPT-6.2 Sol' })],
    })

    expect(resolved.available).toBe(false)
    expect(resolved.defaults.CHAT).toBeUndefined()
  })

  it('keeps the default mix available with no defaults of its own', () => {
    const resolved = resolveModelMix(mixDefinition('default'), {})

    expect(resolved.available).toBe(true)
    expect(resolved.resetsToRecommended).toBe(true)
    expect(resolved.defaults).toEqual({})
  })

  it('folds vision twins into the base model name in the subtitle', () => {
    const models: Partial<Record<Capability, AIModel[]>> = {
      CHAT: [
        model({
          id: 240,
          service: 'Anthropic',
          providerId: 'claude-fable-5',
          name: 'Claude Fable 5',
        }),
      ],
      PIC2TEXT: [
        model({
          id: 241,
          service: 'Anthropic',
          providerId: 'claude-fable-5',
          name: 'Claude Fable 5 (Vision)',
          tag: 'pic2text',
        }),
      ],
    }

    const resolved = resolveModelMix(mixDefinition('anthropic'), models)

    expect(resolved.modelNames).toEqual(['Claude Fable 5'])
  })

  it('moves sorting to gpt-oss-120b on Ollama first, then TrustedTokens', () => {
    // The routing prompts are tuned for gpt-oss-120b; the Europe mix repoints
    // SORT to the same weights — pulled locally on Ollama when available,
    // otherwise served by TrustedTokens (EU jurisdiction). A US sorter must
    // never remain the silent default of this mix when either option exists.
    const ollamaSorter = model({
      id: 79,
      service: 'Ollama',
      providerId: 'gpt-oss:120b',
      name: 'gpt-oss:120b',
    })
    const trustedTokensSorter = model({
      id: 330,
      service: 'TrustedTokens',
      providerId: 'openai/gpt-oss-120b',
      name: 'GPT OSS 120B',
    })
    const mistralChat = model({
      id: 245,
      service: 'Mistral',
      providerId: 'mistral-large-2512',
      name: 'Mistral Large 3',
    })

    const withBoth: Partial<Record<Capability, AIModel[]>> = {
      CHAT: [ollamaSorter, trustedTokensSorter],
      SORT: [ollamaSorter, trustedTokensSorter],
    }
    const trustedTokensOnly: Partial<Record<Capability, AIModel[]>> = {
      CHAT: [mistralChat, trustedTokensSorter],
      SORT: [mistralChat, trustedTokensSorter],
    }
    const neither: Partial<Record<Capability, AIModel[]>> = {
      CHAT: [mistralChat],
      SORT: [mistralChat],
    }

    expect(resolveModelMix(mixDefinition('europe'), withBoth).defaults.SORT).toBe(79)
    expect(resolveModelMix(mixDefinition('europe'), trustedTokensOnly).defaults.SORT).toBe(330)
    expect(resolveModelMix(mixDefinition('europe'), trustedTokensOnly).defaults.CHAT).toBe(245)
    expect(resolveModelMix(mixDefinition('europe'), neither).defaults.SORT).toBeUndefined()
    expect(resolveModelMix(mixDefinition('europe'), neither).defaults.CHAT).toBe(245)
  })

  it('resolves the A2Agent mix when the installation serves those models', () => {
    const chat = model({
      id: 362,
      service: 'A2Agent',
      providerId: 'deepseek-v4-pro',
      name: 'DeepSeek V4 Pro',
    })
    const sort = model({
      id: 365,
      service: 'A2Agent',
      providerId: 'qwen3.8-flash',
      name: 'Qwen3.8 Flash',
    })
    const vision = model({
      id: 366,
      service: 'A2Agent',
      providerId: 'qwen3.8-flash',
      name: 'Qwen3.8 Flash (Vision)',
      tag: 'pic2text',
    })

    const withA2 = resolveModelMix(mixDefinition('a2agent'), {
      CHAT: [chat],
      ANALYZE: [chat],
      SORT: [sort],
      PIC2TEXT: [vision],
    })
    expect(withA2.available).toBe(true)
    expect(withA2.defaults.CHAT).toBe(362)
    expect(withA2.defaults.SORT).toBe(365)
    expect(withA2.defaults.PIC2TEXT).toBe(366)

    const withoutA2 = resolveModelMix(mixDefinition('a2agent'), {
      CHAT: [model({ id: 381, service: 'OpenAI', providerId: 'gpt-6.1-sol', name: 'GPT-6.1 Sol' })],
    })
    expect(withoutA2.available).toBe(false)
  })
})

describe('the Synaplan Demo mix', () => {
  const demoModel = (id: number, providerId: string, tag: string, endpoint?: string) =>
    model({
      id,
      service: 'OpenAICompatible',
      providerId,
      name: `Synaplan Demo · ${providerId === 'free-image' ? 'Image' : 'GPT OSS 120B'}`,
      tag,
      endpoint,
    })

  it('binds the Demo aliases and names the models without the Demo prefix', () => {
    const resolved = resolveModelMix(mixDefinition('demo'), {
      CHAT: [demoModel(400, 'free-chat', 'chat', 'synaplan-demo')],
      SORT: [demoModel(401, 'free-sort', 'chat', 'synaplan-demo')],
      TEXT2PIC: [demoModel(404, 'free-image', 'text2pic', 'synaplan-demo')],
    })

    expect(resolved.available).toBe(true)
    expect(resolved.defaults).toEqual({ CHAT: 400, SORT: 401, TEXT2PIC: 404 })
    expect(resolved.modelNames).toEqual(['GPT OSS 120B', 'Image'])
  })

  // Another OpenAI-compatible endpoint may serve a model called free-chat too.
  it('never matches a free-* model of another endpoint', () => {
    const resolved = resolveModelMix(mixDefinition('demo'), {
      CHAT: [demoModel(500, 'free-chat', 'chat', 'my-lab'), demoModel(501, 'free-chat', 'chat')],
    })

    expect(resolved.available).toBe(false)
    expect(resolved.defaults).toEqual({})
  })
})

describe('resolveModelMixes', () => {
  it('returns one entry per defined mix, in definition order', () => {
    const resolved = resolveModelMixes({})

    expect(resolved.map((mix) => mix.id)).toEqual([
      'demo',
      'default',
      'openai',
      'anthropic',
      'google',
      'xai',
      'a2agent',
      'europe',
    ])
  })
})

describe('isModelMixId', () => {
  it('accepts every defined mix id and nothing else', () => {
    for (const mix of MODEL_MIXES) {
      expect(isModelMixId(mix.id)).toBe(true)
    }
    expect(isModelMixId('groq')).toBe(false)
    expect(isModelMixId(null)).toBe(false)
    expect(isModelMixId(42)).toBe(false)
  })
})
