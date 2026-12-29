import { i18n } from '@/i18n/instance'

/**
 * Format a plan price with its server-configured currency (ISO 4217) in the
 * user's UI language. Falls back to a plain "12.34 XXX" suffix when the code
 * is unknown to the runtime, so a typo in the admin panel never breaks the UI.
 */
export function formatPlanPrice(price: number, currency: string): string {
  const locale = i18n.global.locale.value
  try {
    return new Intl.NumberFormat(locale, { style: 'currency', currency }).format(price)
  } catch {
    return `${price.toFixed(2)} ${currency}`
  }
}

/**
 * An amount of usage in euros, in the user's UI language. The budget is
 * counted in euros whatever currency a plan is priced in. `whole` drops the
 * cents, for a reload amount, which is always a whole number of euros.
 */
export function formatEuros(amount: number, whole = false): string {
  const digits = whole ? 0 : 2
  return new Intl.NumberFormat(i18n.global.locale.value, {
    style: 'currency',
    currency: 'EUR',
    minimumFractionDigits: digits,
    maximumFractionDigits: digits,
  }).format(amount)
}

/**
 * What usage cost, in euros. One answer of a cheap model costs far less
 * than a cent: such an amount shows four decimals, so it does not read as
 * free. Everything from a cent up reads like any other amount.
 */
export function formatUsageEuros(amount: number): string {
  const digits = amount > 0 && amount < 0.01 ? 4 : 2
  return new Intl.NumberFormat(i18n.global.locale.value, {
    style: 'currency',
    currency: 'EUR',
    minimumFractionDigits: digits,
    maximumFractionDigits: digits,
  }).format(amount)
}
