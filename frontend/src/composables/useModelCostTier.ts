import type { AIModel } from '@/types/ai-models'

export type CostTier = 'low' | 'mid' | 'high' | 'free' | 'unknown'

export interface CostTierInfo {
  tier: CostTier
  label: string
  class: string
}

const TIER_CONFIG: Record<CostTier, { label: string; class: string }> = {
  free: { label: 'models.costTier.free', class: 'status-pill--neutral' },
  unknown: { label: 'models.costTier.unknown', class: 'status-pill--neutral' },
  low: { label: 'models.costTier.low', class: 'status-pill--success' },
  mid: { label: 'models.costTier.mid', class: 'status-pill--warning' },
  high: { label: 'models.costTier.high', class: 'status-pill--error' },
}

function computeMedian(sorted: number[]): number {
  if (sorted.length === 0) return 0
  const mid = Math.floor(sorted.length / 2)
  if (sorted.length % 2 === 0) {
    return ((sorted[mid - 1] ?? 0) + (sorted[mid] ?? 0)) / 2
  }
  return sorted[mid] ?? 0
}

interface Price {
  amount: number
  unit: string
}

const peersCache = new WeakMap<readonly AIModel[], Map<string, number>>()

function modelPrice(model: AIModel, capability?: string): Price {
  if (capability === 'TEXT2PIC' || capability === 'PIC2PIC') {
    const priced = model.capabilityPrices?.[capability]
    if (typeof priced === 'number') {
      return { amount: priced, unit: model.comparablePrice?.unit ?? 'image' }
    }
  }
  if (model.comparablePrice !== undefined) {
    return model.comparablePrice ?? { amount: 0, unit: '' }
  }
  // Live voice rows (all per minute) and rows of an older server name no unit.
  return { amount: (model.priceIn ?? 0) + (model.priceOut ?? 0), unit: '' }
}

function getMedianForPeers(peers: readonly AIModel[], unit: string, capability?: string): number {
  const key = `${capability ?? ''}|${unit}`
  const byList = peersCache.get(peers) ?? new Map<string, number>()
  if (!peersCache.has(peers)) peersCache.set(peers, byList)
  const cached = byList.get(key)
  if (cached !== undefined) return cached

  const amounts = peers
    .map((peer) => modelPrice(peer, capability))
    .filter((price) => price.unit === unit && price.amount > 0)
    .map((price) => price.amount)
    .sort((a, b) => a - b)

  const median = computeMedian(amounts)
  byList.set(key, median)
  return median
}

/**
 * Classify a model's cost tier relative to its peers.
 * Peers should be the models shown in the same dropdown. Only those priced in
 * the same unit count: characters and tokens, or clips and seconds, do not compare.
 * Image dropdowns pass the capability so the badge uses the billed per-image price.
 */
export function getCostTier(
  model: AIModel,
  peers: readonly AIModel[],
  capability?: string
): CostTierInfo {
  const { amount, unit } = modelPrice(model, capability)

  if (model.priceKnown === false && amount <= 0) {
    return { ...TIER_CONFIG.unknown, tier: 'unknown' }
  }

  if (amount <= 0) return { ...TIER_CONFIG.free, tier: 'free' }

  const median = getMedianForPeers(peers, unit, capability)

  if (median <= 0) return { ...TIER_CONFIG.mid, tier: 'mid' }

  let tier: CostTier
  if (amount <= median * 0.5) {
    tier = 'low'
  } else if (amount <= median * 2) {
    tier = 'mid'
  } else {
    tier = 'high'
  }

  return { tier, ...TIER_CONFIG[tier] }
}
