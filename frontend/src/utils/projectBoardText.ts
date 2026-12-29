import { repeatRhythm } from './projectBoardGroups'

/**
 * A proposed change to a board item in a few words: the new day, place,
 * amount, title or rhythm. A day with a time of day names the time too, so a change of
 * the hour alone does not read like no change, and an end on the same day is
 * its time alone. A place or a rhythm that is taken away is named as gone.
 * Fields it has no words for are left out; an empty string means the caller
 * asks without naming the change.
 */
export function proposedChangeText(
  fields: Record<string, unknown>,
  day: (date: Date) => string,
  clock: (date: Date) => string,
  repeats: (rhythm: string) => string,
  gone: (what: 'place' | 'rhythm') => string
): string {
  const parts: string[] = []
  let start: Date | null = null
  for (const key of ['title', 'dueAt', 'startAt', 'endAt', 'place', 'amount']) {
    const value = fields[key]
    if (key === 'place' && value === null) parts.push(gone('place'))
    if (value === undefined || value === null || value === '') continue
    if (key === 'title' || key === 'place' || key === 'amount') {
      if (typeof value === 'string' || typeof value === 'number') parts.push(String(value))
      continue
    }
    if (typeof value !== 'string') continue
    // A calendar day stays that day in every zone.
    const allDay = /^\d{4}-\d{2}-\d{2}$/.test(value)
    const date = new Date(allDay ? `${value}T12:00:00` : value)
    if (Number.isNaN(date.getTime())) continue
    if (key === 'startAt' && !allDay) start = date
    if (key === 'endAt' && !allDay && start?.toDateString() === date.toDateString()) {
      parts.push(`${parts.pop()}–${clock(date)}`)
      continue
    }
    parts.push(allDay ? day(date) : `${day(date)}, ${clock(date)}`)
  }
  const rhythm = typeof fields.rrule === 'string' ? repeatRhythm(fields.rrule) : null
  if (rhythm) parts.push(repeats(rhythm))
  if (fields.rrule === null) parts.push(gone('rhythm'))
  return parts.join(', ')
}

/**
 * A cost in its currency; without a known currency, the plain number.
 * Nothing is converted or rounded: a currency that is written without cents
 * (yen, won) still shows the cents a cost was written with.
 */
export function boardAmountText(
  amount: string | number | null,
  currency: string | null | undefined,
  locale: string
): string {
  if (amount === null || amount === '') return ''
  const value = Number(amount)
  if (!Number.isFinite(value)) return ''
  const plain = { minimumFractionDigits: 2, maximumFractionDigits: 2 }
  if (currency) {
    try {
      const money = new Intl.NumberFormat(locale, { style: 'currency', currency })
      const cents = (money.resolvedOptions().maximumFractionDigits ?? 2) < 2
      if (!cents || Number.isInteger(value)) return money.format(value)
      return new Intl.NumberFormat(locale, { style: 'currency', currency, ...plain }).format(value)
    } catch {
      // Not a code this browser knows: the number alone is still right.
    }
  }
  return new Intl.NumberFormat(locale, plain).format(value)
}
