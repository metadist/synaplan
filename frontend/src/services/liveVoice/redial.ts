import type { LiveEndReason } from './terminal'

/** Tries in a row to bring a dropped call back before it ends as lost. */
export const MAX_REDIALS = 3

/** Calls per conversation that come back on their own after the provider ended them. */
export const MAX_DROP_REDIALS = 3

const REDIAL_DELAYS_MS = [500, 2_000, 5_000]

/** A short pause first, longer ones after: a network switch needs a moment. */
export function redialDelay(attempt: number): number {
  return REDIAL_DELAYS_MS[Math.min(attempt, REDIAL_DELAYS_MS.length - 1)] ?? 0
}

/**
 * How often one conversation may dial again by itself. A turn that arrives
 * refills the tries in a row. It does not refill the drops: a call the server
 * ended on a provider fault comes back without asking, as a lost network
 * does, but a provider that fails after every answer ends the call for good.
 */
export function createRedialBudget() {
  let inARow = 0
  let drops = 0
  let timer: ReturnType<typeof setTimeout> | undefined
  return {
    left: (): boolean => inARow < MAX_REDIALS,
    /** Runs the dial after the pause this try has earned. */
    later(dial: () => void): void {
      timer = setTimeout(dial, redialDelay(inARow++))
    },
    cancel(): void {
      clearTimeout(timer)
    },
    turnArrived(): void {
      inARow = 0
    },
    /** True when a connected call that ended this way is dialled again. */
    takeDrop(reason: LiveEndReason, connected: boolean): boolean {
      if (!connected || reason !== 'provider_error' || drops >= MAX_DROP_REDIALS) return false
      drops += 1
      return true
    },
    reset(): void {
      inARow = 0
      drops = 0
    },
  }
}
