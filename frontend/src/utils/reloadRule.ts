/**
 * The numbers of the automated reload as lists to pick from, and the rule
 * they make. Nothing here keeps state: the card that shows the lists does.
 */
import type { ReloadNumbers, ReloadSettings } from '@/services/api/subscriptionApi'

/** The amounts offered, where the install allows them. Its smallest and largest amount are always offered. */
const AMOUNTS = [10, 20, 30, 50, 100, 150, 200]
/** The budget left at which a reload can start. Only the ones under the amount are offered. */
const LINES = [1, 2, 5, 10, 20, 50, 100]

/** What the person picked in the three lists. */
export interface PickedReload {
  /** Null while the account has no amount and none is picked. */
  amount: number | null
  /** The budget left at which a reload starts. */
  trigger: number
  /** The most reloads in one billing month. */
  cap: number
}

const sorted = (values: number[]): number[] => [...new Set(values)].sort((a, b) => a - b)

/** The amounts to pick from: the common ones inside the limits, the limits themselves, and the stored one. */
export function amountChoices(settings: ReloadSettings): number[] {
  const { min_eur: min, max_eur: max } = settings.limits
  const stored = settings.amount_eur === null ? [] : [settings.amount_eur]
  return sorted([...AMOUNTS.filter((value) => value >= min && value <= max), min, max, ...stored])
}

/**
 * The lines to pick from for an amount: the common ones under it, the one
 * the server holds (also when it is the install's own value, such as
 * 2.50), and the one that is picked. Empty when no line is under the
 * amount.
 */
export function lineChoices(
  settings: ReloadSettings,
  amount: number | null,
  picked: number
): number[] {
  const ceiling = amount ?? settings.limits.max_eur
  const under = [...LINES, settings.trigger_eur].filter((line) => line < ceiling)
  return under.length === 0 ? [] : sorted([...under, picked])
}

/** The highest common line under an amount, or null when there is none. */
export function lineUnder(amount: number): number | null {
  const under = LINES.filter((line) => line < amount)
  return under.length > 0 ? under[under.length - 1] : null
}

/** The picked numbers that differ from what the server holds. */
export function changedNumbers(settings: ReloadSettings, picked: PickedReload): ReloadNumbers {
  return {
    ...(picked.amount !== null && picked.amount !== settings.amount_eur
      ? { amountEur: picked.amount }
      : {}),
    ...(picked.trigger !== settings.trigger_eur ? { triggerEur: picked.trigger } : {}),
    ...(picked.cap !== settings.cap ? { maxPerPeriod: picked.cap } : {}),
  }
}

/**
 * The rule as the lists show it. A consent is sent with all of it, so the
 * server stores what the person read and not what another tab left there.
 * A line that is no whole euro is the install's own: it cannot be sent, and
 * the server keeps it. The same holds for a number of reloads outside what
 * can be chosen.
 */
export function ruleOf(settings: ReloadSettings, picked: PickedReload): ReloadNumbers {
  const wholeLine = Number.isInteger(picked.trigger) && picked.trigger >= 1
  const underAmount = picked.amount !== null && picked.trigger < picked.amount
  const canChoose = picked.cap >= 1 && picked.cap <= settings.limits.max_per_period
  return {
    ...(picked.amount !== null ? { amountEur: picked.amount } : {}),
    ...(wholeLine && underAmount ? { triggerEur: picked.trigger } : {}),
    ...(canChoose ? { maxPerPeriod: picked.cap } : {}),
  }
}
