import { describe, it, expect } from 'vitest'
import { getProviderIcon, getProviderFlag, isLocalSelfHostedProvider } from '@/utils/providerIcons'

describe('Provider Icons Utility', () => {
  it('should return OpenAI icon for openai service', () => {
    expect(getProviderIcon('openai')).toBe('simple-icons:openai')
    expect(getProviderIcon('OpenAI')).toBe('simple-icons:openai')
  })

  it('should NOT return the OpenAI icon for the OpenAI-compatible (local) service', () => {
    // "openaicompatible" contains "openai" — it must be matched first so a
    // self-hosted/local endpoint never shows the OpenAI logo.
    expect(getProviderIcon('OpenAICompatible')).toBe('mdi:server-network')
    expect(getProviderIcon('openaicompatible')).toBe('mdi:server-network')
    expect(getProviderIcon('openai-compatible')).toBe('mdi:server-network')
  })

  it('should return Anthropic icon for anthropic service', () => {
    expect(getProviderIcon('anthropic')).toBe('simple-icons:anthropic')
    expect(getProviderIcon('Anthropic')).toBe('simple-icons:anthropic')
  })

  it('should return Google icon for google service', () => {
    expect(getProviderIcon('google')).toBe('logos:google-icon')
    expect(getProviderIcon('Google AI')).toBe('logos:google-icon')
  })

  it('should return Groq icon for groq service', () => {
    expect(getProviderIcon('groq')).toBe('simple-icons:groq')
  })

  it('should return Ollama icon for ollama service', () => {
    expect(getProviderIcon('ollama')).toBe('simple-icons:ollama')
  })

  it('should return a microphone icon for local Whisper', () => {
    expect(getProviderIcon('Whisper')).toBe('mdi:microphone')
  })

  it('should return Stability AI icon for stability service', () => {
    expect(getProviderIcon('stability')).toBe('simple-icons:stabilityai')
  })

  it('should return ElevenLabs icon for elevenlabs service', () => {
    expect(getProviderIcon('elevenlabs')).toBe('simple-icons:elevenlabs')
  })

  it('should return Runway icon for runway service', () => {
    expect(getProviderIcon('runway')).toBe('mdi:runway')
  })

  it('should return HuggingFace icon for huggingface service', () => {
    expect(getProviderIcon('huggingface')).toBe('simple-icons:huggingface')
    expect(getProviderIcon('HuggingFace')).toBe('simple-icons:huggingface')
    expect(getProviderIcon('Hugging Face')).toBe('simple-icons:huggingface')
  })

  it('should return a shield icon for TrustedTokens', () => {
    expect(getProviderIcon('TrustedTokens')).toBe('mdi:shield-check')
    expect(getProviderIcon('trustedtokens')).toBe('mdi:shield-check')
    expect(getProviderIcon('trusted tokens')).toBe('mdi:shield-check')
  })

  it('should return the Meta icon for Meta', () => {
    expect(getProviderIcon('Meta')).toBe('logos:meta-icon')
    expect(getProviderIcon('meta')).toBe('logos:meta-icon')
  })

  it('should return the Cerebras icon for Cerebras', () => {
    expect(getProviderIcon('Cerebras')).toBe('logos:cerebras-icon')
    expect(getProviderIcon('cerebras')).toBe('logos:cerebras-icon')
  })

  it('should return a gateway icon for A2Agent', () => {
    expect(getProviderIcon('A2Agent')).toBe('mdi:transit-connection-variant')
    expect(getProviderIcon('a2agent')).toBe('mdi:transit-connection-variant')
    expect(getProviderIcon('a2-agent')).toBe('mdi:transit-connection-variant')
  })

  it('should return default robot icon for unknown service', () => {
    expect(getProviderIcon('unknown')).toBe('mdi:robot')
    expect(getProviderIcon('')).toBe('mdi:robot')
  })

  it('should be case insensitive', () => {
    expect(getProviderIcon('OPENAI')).toBe('simple-icons:openai')
    expect(getProviderIcon('AnThRoPiC')).toBe('simple-icons:anthropic')
  })
})

describe('Provider Flag Utility', () => {
  it('should return the US flag for OpenAI', () => {
    expect(getProviderFlag('openai')).toBe('circle-flags:us')
  })

  it('should return a local pin (not a country flag) for self-hosted engines', () => {
    // These run on the operator's machine. A German flag implied Synaplan-DE
    // hosting and looked wrong on every local Ollama install.
    expect(getProviderFlag('ollama')).toBe('mdi:map-marker')
    expect(getProviderFlag('Ollama')).toBe('mdi:map-marker')
    expect(getProviderFlag('piper')).toBe('mdi:map-marker')
    expect(getProviderFlag('triton')).toBe('mdi:map-marker')
    expect(getProviderFlag('OpenAICompatible')).toBe('mdi:map-marker')
    expect(getProviderFlag('openaicompatible')).toBe('mdi:map-marker')
  })

  it('should return the German flag for TrustedTokens', () => {
    expect(getProviderFlag('TrustedTokens')).toBe('circle-flags:de')
    expect(getProviderFlag('trustedtokens')).toBe('circle-flags:de')
    expect(getProviderFlag('trusted-tokens')).toBe('circle-flags:de')
  })

  it('should return the US flag for Meta', () => {
    expect(getProviderFlag('Meta')).toBe('circle-flags:us')
    expect(getProviderFlag('meta')).toBe('circle-flags:us')
  })

  it('should return the US flag for Cerebras', () => {
    expect(getProviderFlag('Cerebras')).toBe('circle-flags:us')
    expect(getProviderFlag('cerebras')).toBe('circle-flags:us')
  })

  it('should return the Turkish flag for LLMTR', () => {
    expect(getProviderFlag('LLMTR')).toBe('circle-flags:tr')
    expect(getProviderFlag('llmtr')).toBe('circle-flags:tr')
    expect(getProviderIcon('LLMTR')).toBe('mdi:robot-outline')
  })

  it('should return the OpenRouter icon and the world flag, because the host varies', () => {
    expect(getProviderIcon('OpenRouter')).toBe('simple-icons:openrouter')
    expect(getProviderIcon('openrouter')).toBe('simple-icons:openrouter')
    expect(getProviderFlag('OpenRouter')).toBe('circle-flags:un')
  })

  it('should return the EU flag for TensorX', () => {
    expect(getProviderFlag('TensorX')).toBe('circle-flags:eu')
    expect(getProviderFlag('tensorx')).toBe('circle-flags:eu')
    expect(getProviderIcon('TensorX')).toBe('mdi:chip')
  })

  it('should return the Hetzner glyph and the EU flag for Hetzner', () => {
    expect(getProviderIcon('Hetzner')).toBe('simple-icons:hetzner')
    expect(getProviderIcon('hetzner')).toBe('simple-icons:hetzner')
    expect(getProviderFlag('Hetzner')).toBe('circle-flags:eu')
    expect(getProviderFlag('hetzner')).toBe('circle-flags:eu')
  })

  it('should return the French flag for Scaleway', () => {
    expect(getProviderFlag('Scaleway')).toBe('circle-flags:fr')
    expect(getProviderFlag('scaleway')).toBe('circle-flags:fr')
    expect(getProviderIcon('Scaleway')).toBe('simple-icons:scaleway')
  })

  it('should return the Chinese flag for A2Agent', () => {
    expect(getProviderFlag('A2Agent')).toBe('circle-flags:cn')
    expect(getProviderFlag('a2agent')).toBe('circle-flags:cn')
    expect(getProviderFlag('a2-agent')).toBe('circle-flags:cn')
  })

  it('should classify only self-hosted engines as local', () => {
    expect(isLocalSelfHostedProvider('ollama')).toBe(true)
    expect(isLocalSelfHostedProvider('whisper')).toBe(true)
    expect(isLocalSelfHostedProvider('triton')).toBe(true)
    expect(isLocalSelfHostedProvider('TrustedTokens')).toBe(false)
    expect(isLocalSelfHostedProvider('A2Agent')).toBe(false)
    expect(isLocalSelfHostedProvider('openai')).toBe(false)
  })
})
