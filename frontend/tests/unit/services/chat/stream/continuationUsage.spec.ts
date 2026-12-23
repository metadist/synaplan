import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { Message } from '@/stores/history'
import {
  aggregateTurnUsage,
  useUsageTaximeterStore,
  type MessageUsage,
} from '@/stores/usageTaximeter'
import { continuationHandlers } from '@/services/chat/stream/handlers/continuation'
import { assistantMessage, fakeContinueTurn } from './fakeTurn'

const gate = vi.hoisted(() => ({ enabled: true }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ isAuthenticated: true }) }))
vi.mock('@/stores/config', () => ({ useConfigStore: () => ({ usageTaximeter: gate }) }))
vi.mock('@/api/usageApi', () => ({
  getUsageSummary: vi.fn(async () => ({ todayCost: '0.10', todayTokens: 100 })),
}))

function usage(
  cost: string,
  totalTokens: number,
  kind = 'LLM',
  modelKey = 'openai:gpt-5'
): MessageUsage {
  return { promptTokens: 0, completionTokens: 0, totalTokens, cost, modelKey, kind }
}

const sorting = usage('0.001000', 100, 'SORT', 'groq:sorter')
const firstPart = usage('0.030000', 3_000)
const secondPart = usage('0.020000', 2_000)

/** A cut-off answer whose stored message holds `stored` once it is read after the continuation. */
function continuedTurn(stored: Partial<Message> | null) {
  const taximeter = useUsageTaximeterStore()
  const message = assistantMessage({
    backendMessageId: 501,
    usage: firstPart,
    usageExtra: [sorting],
  })
  const turn = { ...fakeContinueTurn(message), usage: taximeter }
  taximeter.seedFromHistory(turn.history.messages)
  vi.mocked(turn.history.reconcileMessage).mockImplementation(async () => {
    if (stored) Object.assign(message, stored)
  })
  return { taximeter, turn, message }
}

async function complete(turn: ReturnType<typeof continuedTurn>['turn']): Promise<void> {
  continuationHandlers.complete({ status: 'complete', messageId: 501, usage: secondPart }, turn)
  await vi.waitFor(() => expect(turn.history.reconcileMessage).toHaveBeenCalled())
  await new Promise((resolve) => setTimeout(resolve, 0))
}

beforeEach(() => {
  gate.enabled = true
  setActivePinia(createPinia())
})

describe('cost of a continued answer', () => {
  it.each([
    ['the stored message was read', { usage: secondPart, usageExtra: [sorting, firstPart] }],
    ['the stored message could not be read', null],
  ])('is the sum of its parts in the footer and in the list when %s', async (_case, stored) => {
    const { taximeter, turn, message } = continuedTurn(stored)

    await complete(turn)

    const total = aggregateTurnUsage(message.usage, message.usageExtra)
    expect(total?.cost).toBeCloseTo(0.051, 6)
    expect(total?.totalTokens).toBe(5_100)
    const answering = taximeter.models.find((model) => model.modelKey === 'openai:gpt-5')
    expect(answering?.cost).toBeCloseTo(0.05, 6)
    expect(answering?.tokens).toBe(5_000)
  })

  it.each([
    ['the stored message was read', { usage: null, usageExtra: [sorting, firstPart] }],
    ['the stored message could not be read', null],
  ])(
    'counts the earlier part once when the continuation reports no usage and %s',
    async (_case, stored) => {
      const { turn, message } = continuedTurn(stored)

      continuationHandlers.complete({ status: 'complete', messageId: 501 }, turn)
      await vi.waitFor(() => expect(turn.history.reconcileMessage).toHaveBeenCalled())
      await new Promise((resolve) => setTimeout(resolve, 0))

      expect(message.usage).toBeNull()
      expect(message.usageExtra).toEqual([sorting, firstPart])
      expect(aggregateTurnUsage(message.usage, message.usageExtra)?.cost).toBeCloseTo(0.031, 6)
    }
  )

  it('leaves the list alone while the display is off', async () => {
    gate.enabled = false
    const { taximeter, turn } = continuedTurn(null)
    const seed = vi.spyOn(taximeter, 'seedFromHistory')

    await complete(turn)

    expect(seed).not.toHaveBeenCalled()
  })
})
