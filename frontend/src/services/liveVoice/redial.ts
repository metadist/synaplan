/** Tries in a row to bring a dropped call back before it ends as lost. */
export const MAX_REDIALS = 3

const REDIAL_DELAYS_MS = [500, 2_000, 5_000]

/** A short pause first, longer ones after: a network switch needs a moment. */
export function redialDelay(attempt: number): number {
  return REDIAL_DELAYS_MS[Math.min(attempt, REDIAL_DELAYS_MS.length - 1)] ?? 0
}
