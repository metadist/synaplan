/** Levels that mean "do not reason". `low` is a real level, not off. */
const SKIP_LEVELS = new Set(['none', 'minimal'])

export function modelReasoningLevels(
  model: { reasoningLevels?: string[] } | null | undefined
): string[] {
  const levels = model?.reasoningLevels
  if (!levels || levels.length === 0) {
    return []
  }

  return levels.filter((level) => level.length > 0)
}

export function initialReasoningLevel(
  levels: string[],
  preferred: string | null | undefined
): string {
  if (preferred && levels.includes(preferred)) {
    return preferred
  }

  return levels[0] ?? ''
}

export function reasoningSendFlags(
  levels: string[],
  chosen: string,
  thinkingEnabled: boolean
): { includeReasoning: boolean; reasoningEffort?: string } {
  if (levels.includes(chosen)) {
    return {
      includeReasoning: !SKIP_LEVELS.has(chosen),
      reasoningEffort: chosen,
    }
  }

  return { includeReasoning: thinkingEnabled }
}

/**
 * How full the brain on the model chip is at each level: empty when
 * reasoning is off, a third at medium, two thirds at high, full at maximum.
 * A word on the chip ("Medium") read as the price after a model with the
 * badge "High cost" was picked; a fill does not.
 */
const LEVEL_FILL = new Map<string, number>([
  ['none', 0],
  ['minimal', 1 / 12],
  ['low', 1 / 6],
  ['medium', 1 / 3],
  ['high', 2 / 3],
  ['xhigh', 5 / 6],
  ['max', 1],
])

/** The fill from 0 to 1 for a level, or null for a level the chip does not know. */
export function reasoningLevelFill(level: string): number | null {
  return LEVEL_FILL.get(level) ?? null
}
