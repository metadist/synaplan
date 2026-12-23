import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { Message } from '@/stores/history'
import {
  aggregateTurnUsage,
  useUsageTaximeterStore,
  type MessageUsage,
} from '@/stores/usageTaximeter'
import { memberCompletionHandlers } from '@/services/chat/stream/handlers/completion'
import { assistantMessage, fakeMemberTurn } from './fakeTurn'

const gate = vi.hoisted(() => ({ enabled: true }))
vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ isAuthenticated: true }) }))
vi.mock('@/stores/config', () => ({ useConfigStore: () => ({ usageTaximeter: gate }) }))
vi.mock('@/api/usageApi', () => ({
  getUsageSummary: vi.fn(async () => ({ todayCost: '0.10', todayTokens: 100 })),
}))

const SONNET = 'anthropic:claude-sonnet-5-5'

function usage(cost: string, totalTokens: number): MessageUsage {
  return {
    promptTokens: 0,
    completionTokens: 0,
    totalTokens,
    cost,
    modelKey: SONNET,
    kind: 'LLM',
  }
}

const firstCall = usage('0.037733', 12_000)
const restOfRun = usage('0.052669', 15_000)

/** A turn on the real taximeter whose stored message holds `stored` once it is read. */
function turnWithStoredUsage(stored: Partial<Message>, incognito = false) {
  const taximeter = useUsageTaximeterStore()
  const message = assistantMessage()
  const turn = fakeMemberTurn(message, { usage: taximeter, incognito })
  vi.mocked(turn.history.reconcileMessage).mockImplementation(async () => {
    Object.assign(message, stored)
  })
  return { taximeter, turn, message }
}

async function complete(turn: ReturnType<typeof fakeMemberTurn>): Promise<void> {
  memberCompletionHandlers.complete({ status: 'complete', messageId: 501, usage: firstCall }, turn)
  await vi.waitFor(() => expect(turn.run.release).toHaveBeenCalled())
  await new Promise((resolve) => setTimeout(resolve, 0))
}

beforeEach(() => {
  gate.enabled = true
  setActivePinia(createPinia())
})

describe('cost of an answer that made several model calls', () => {
  it('shows the whole run live, the same as after a reload', async () => {
    const { taximeter, turn, message } = turnWithStoredUsage({
      usage: firstCall,
      usageExtra: [restOfRun],
    })

    await complete(turn)

    expect(taximeter.models).toHaveLength(1)
    expect(taximeter.models[0].cost).toBeCloseTo(0.090402, 6)
    expect(taximeter.models[0].tokens).toBe(27_000)
    expect(aggregateTurnUsage(message.usage, message.usageExtra)?.cost).toBeCloseTo(0.090402, 6)

    const live = taximeter.models[0].cost
    taximeter.seedFromHistory(turn.history.messages)
    expect(taximeter.models[0].cost).toBeCloseTo(live, 6)
  })

  it('counts an answer with a single call once', async () => {
    const { taximeter, turn } = turnWithStoredUsage({ usage: firstCall })

    await complete(turn)

    expect(taximeter.models).toHaveLength(1)
    expect(taximeter.models[0].cost).toBeCloseTo(0.037733, 6)
    expect(taximeter.models[0].tokens).toBe(12_000)
  })

  it('keeps the live amount of an incognito answer, which no stored message replaces', async () => {
    const { taximeter, turn } = turnWithStoredUsage({}, true)

    await complete(turn)

    expect(turn.history.reconcileMessage).not.toHaveBeenCalled()
    expect(taximeter.models[0].cost).toBeCloseTo(0.037733, 6)
  })

  it('leaves the list alone while the display is off', async () => {
    gate.enabled = false
    const { taximeter, turn } = turnWithStoredUsage({ usage: firstCall, usageExtra: [restOfRun] })

    await complete(turn)

    expect(turn.history.reconcileMessage).toHaveBeenCalled()
    expect(taximeter.models).toHaveLength(0)
  })
})
