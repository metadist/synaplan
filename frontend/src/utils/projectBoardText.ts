/**
 * A proposed change to a board item in a few words: the new day, amount
 * or title. Fields it has no words for are left out; an empty string
 * means the caller asks without naming the change.
 */
export function proposedChangeText(
  fields: Record<string, unknown>,
  day: (date: Date) => string
): string {
  const parts: string[] = []
  for (const key of ['title', 'dueAt', 'startAt', 'endAt', 'amount']) {
    const value = fields[key]
    if (value === undefined || value === null || value === '') continue
    if (key === 'title' || key === 'amount') {
      if (typeof value === 'string' || typeof value === 'number') parts.push(String(value))
      continue
    }
    if (typeof value !== 'string') continue
    // A calendar day stays that day in every zone.
    const date = new Date(/^\d{4}-\d{2}-\d{2}$/.test(value) ? `${value}T12:00:00` : value)
    if (!Number.isNaN(date.getTime())) parts.push(day(date))
  }
  return parts.join(', ')
}
