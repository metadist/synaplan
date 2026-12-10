import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

import ApiModelIds from '@/components/config/ApiModelIds.vue'

const { fetchApiModelIds, success, error } = vi.hoisted(() => ({
  fetchApiModelIds: vi.fn(),
  success: vi.fn(),
  error: vi.fn(),
}))

vi.mock('@/services/api/apiModelIdsApi', () => ({ fetchApiModelIds }))

vi.mock('@/composables/useNotification', () => ({
  useNotification: () => ({ success, error }),
}))

const LIST = {
  models: [
    {
      id: 'gpt-oss-120b',
      kind: 'chat',
      name: 'GPT OSS 120B',
      provider: 'Cerebras',
      contextWindow: 131072,
      reasoning: true,
      vision: false,
      tools: true,
    },
    {
      id: 'claude-opus-5-5',
      kind: 'chat',
      name: 'Claude Opus 5.5',
      provider: 'Anthropic',
      contextWindow: null,
      reasoning: true,
      vision: true,
      tools: true,
    },
    {
      id: 'bge-m3',
      kind: 'embedding',
      name: 'BGE M3',
      provider: 'Ollama',
      contextWindow: null,
      reasoning: false,
      vision: false,
      tools: false,
    },
  ],
  assistants: [{ id: 'assistant:support-bot', name: 'Support bot' }],
}

describe('ApiModelIds', () => {
  let wrapper: VueWrapper | null = null

  beforeEach(() => {
    fetchApiModelIds.mockReset()
    success.mockReset()
    error.mockReset()
  })

  afterEach(() => {
    wrapper?.unmount()
    wrapper = null
  })

  const mountList = async () => {
    wrapper = mount(ApiModelIds)
    await flushPromises()
    return wrapper
  }

  const ids = (page: VueWrapper) =>
    page.findAll('[data-testid="text-api-model-id"]').map((node) => node.text())

  it('lists every id in the order of /v1/models, assistants last, with what a client form asks', async () => {
    fetchApiModelIds.mockResolvedValue(LIST)
    const page = await mountList()

    expect(ids(page)).toEqual([
      'gpt-oss-120b',
      'claude-opus-5-5',
      'bge-m3',
      'assistant:support-bot',
    ])
    const first = page.findAll('[data-testid="row-api-model"]')[0]
    expect(first.text()).toContain('GPT OSS 120B · Cerebras · Chat · 131K tokens context')
    expect(first.find('[data-testid="badge-api-model-reasoning"]').text()).toBe('Reasoning')
    expect(first.find('[data-testid="badge-api-model-tools"]').text()).toBe('Tool calls')
    expect(first.find('[data-testid="badge-api-model-vision"]').exists()).toBe(false)
    expect(page.get('[data-testid="text-api-models-count"]').text()).toBe('4 of 4 IDs')
  })

  it('narrows the list by search and by kind', async () => {
    fetchApiModelIds.mockResolvedValue(LIST)
    const page = await mountList()

    await page.get('[data-testid="input-api-models-search"]').setValue('anthropic')
    expect(ids(page)).toEqual(['claude-opus-5-5'])

    await page.get('[data-testid="input-api-models-search"]').setValue('')
    await page.get('[data-testid="select-api-models-kind"]').setValue('assistant')
    expect(ids(page)).toEqual(['assistant:support-bot'])
    expect(page.get('[data-testid="text-api-models-count"]').text()).toBe('1 of 4 IDs')

    await page.get('[data-testid="input-api-models-search"]').setValue('nothing like this')
    expect(page.find('[data-testid="list-api-models"]').exists()).toBe(false)
    expect(page.find('[data-testid="text-api-models-no-match"]').exists()).toBe(true)
  })

  it('offers only the kinds the list has', async () => {
    fetchApiModelIds.mockResolvedValue(LIST)
    const page = await mountList()

    const options = page
      .findAll('[data-testid="select-api-models-kind"] option')
      .map((option) => option.attributes('value'))
    expect(options).toEqual(['', 'chat', 'embedding', 'assistant'])
  })

  it('copies the id that was clicked', async () => {
    const writeText = vi.fn().mockResolvedValue(undefined)
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } })
    fetchApiModelIds.mockResolvedValue(LIST)
    const page = await mountList()

    const button = page.findAll('[data-testid="btn-copy-api-model-id"]')[1]
    expect(button.attributes('aria-label')).toBe('Copy claude-opus-5-5')
    await button.trigger('click')
    await flushPromises()

    expect(writeText).toHaveBeenCalledWith('claude-opus-5-5')
    expect(success).toHaveBeenCalled()
    expect(button.text()).toContain('Copied!')
  })

  it('says so when the list cannot be loaded', async () => {
    fetchApiModelIds.mockRejectedValue(new Error('offline'))
    const page = await mountList()

    expect(page.get('[data-testid="text-api-models-error"]').attributes('role')).toBe('alert')
    expect(page.find('[data-testid="list-api-models"]').exists()).toBe(false)
  })
})
