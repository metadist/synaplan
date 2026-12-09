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

function getAverageCost(model: AIModel): number {
  return ((model.priceIn ?? 0) + (model.priceOut ?? 0)) / 2
}

function computeMedian(sorted: number[]): number {
  if (sorted.length === 0) return 0
  const mid = Math.floor(sorted.length / 2)
  if (sorted.length % 2 === 0) {
    return ((sorted[mid - 1] ?? 0) + (sorted[mid] ?? 0)) / 2
  }
  return sorted[mid] ?? 0
}

const peersCache = new WeakMap<readonly AIModel[], Map<string, number>>()

function modelCost(model: AIModel, capability?: string): number {
  if (capability === 'TEXT2PIC' || capability === 'PIC2PIC') {
    const priced = model.capabilityPrices?.[capability]
    if (typeof priced === 'number') return priced
  }
  return getAverageCost(model)
}

function getMedianForPeers(peers: readonly AIModel[], capability?: string): number {
  const key = capability ?? ''
  const byCapability = peersCache.get(peers) ?? new Map<string, number>()
  if (!peersCache.has(peers)) peersCache.set(peers, byCapability)
  const cached = byCapability.get(key)
  if (cached !== undefined) return cached

  const costs = peers
    .map((peer) => modelCost(peer, capability))
    .filter((c) => c > 0)
    .sort((a, b) => a - b)

  const median = computeMedian(costs)
  byCapability.set(key, median)
  return median
}

/**
 * Classify a model's cost tier relative to its peers.
 * Peers should be the models shown in the same dropdown.
 * Image dropdowns pass the capability so the badge uses the billed per-image price.
 */
export function getCostTier(
  model: AIModel,
  peers: readonly AIModel[],
  capability?: string
): CostTierInfo {
  const avgCost = modelCost(model, capability)

  if (model.priceKnown === false && avgCost <= 0) {
    return { ...TIER_CONFIG.unknown, tier: 'unknown' }
  }

  if (avgCost <= 0) return { ...TIER_CONFIG.free, tier: 'free' }

  const median = getMedianForPeers(peers, capability)

  if (median <= 0) return { ...TIER_CONFIG.mid, tier: 'mid' }

  let tier: CostTier
  if (avgCost <= median * 0.5) {
    tier = 'low'
  } else if (avgCost <= median * 2) {
    tier = 'mid'
  } else {
    tier = 'high'
  }

  return { tier, ...TIER_CONFIG[tier] }
}
