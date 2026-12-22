/** One time a date takes place: a single date has one, a repeating date many. */
export interface Occurrence {
  start: Date
  end: Date | null
  /** Its last day is before today */
  over: boolean
}

type Frequency = 'DAILY' | 'WEEKLY' | 'MONTHLY' | 'YEARLY'

interface RuleDay {
  /** "2MO" is the second Monday, "-1FR" the last Friday; null is every such day */
  ordinal: number | null
  /** 0 is Sunday */
  weekday: number
}

interface Rule {
  freq: Frequency
  interval: number
  count: number | null
  until: Date | null
  days: RuleDay[]
}

const WEEKDAYS = ['SU', 'MO', 'TU', 'WE', 'TH', 'FR', 'SA']
const DAY_MS = 86_400_000
/** Periods looked at before a rule counts as ended: a rule can name a day that never comes. */
const MAX_PERIODS = 1500

function startOfDay(date: Date): Date {
  return new Date(date.getFullYear(), date.getMonth(), date.getDate())
}

/** Whole calendar days from `a` to `b`, whatever the clock changes in between. */
function daysBetween(a: Date, b: Date): number {
  const utc = (d: Date) => Date.UTC(d.getFullYear(), d.getMonth(), d.getDate())
  return Math.round((utc(b) - utc(a)) / DAY_MS)
}

/** "20261231" ends with that day here; "20261231T170000Z" at that moment. */
function untilOf(value: string | undefined): Date | null {
  const match = /^(\d{4})(\d{2})(\d{2})(?:T(\d{2})(\d{2})(\d{2})Z)?$/.exec(value ?? '')
  if (!match) return null
  const [year, month, day, hour, minute, second] = match.slice(1).map(Number)
  return match[4] === undefined
    ? new Date(year, month - 1, day, 23, 59, 59, 999)
    : new Date(Date.UTC(year, month - 1, day, hour, minute, second))
}

function daysOf(value: string | undefined): RuleDay[] {
  return (value ?? '').split(',').flatMap((part) => {
    const match = /^([+-]?\d)?([A-Z]{2})$/.exec(part)
    const weekday = WEEKDAYS.indexOf(match?.[2] ?? '')
    return weekday < 0 ? [] : [{ ordinal: match?.[1] ? Number(match[1]) : null, weekday }]
  })
}

/** The part of an RRULE the board stores; null for a rule it cannot read. */
function ruleOf(rrule: string): Rule | null {
  const parts = new Map<string, string>()
  for (const pair of rrule
    .toUpperCase()
    .replace(/^RRULE:/, '')
    .split(';')) {
    const [key, value] = pair.split('=')
    if (key && value) parts.set(key, value)
  }
  const freq = parts.get('FREQ')
  if (freq !== 'DAILY' && freq !== 'WEEKLY' && freq !== 'MONTHLY' && freq !== 'YEARLY') return null
  const count = Number(parts.get('COUNT'))
  return {
    freq,
    interval: Math.max(1, Number(parts.get('INTERVAL')) || 1),
    count: Number.isInteger(count) && count > 0 ? count : null,
    until: untilOf(parts.get('UNTIL')),
    days: daysOf(parts.get('BYDAY')),
  }
}

/** The days of the rule from `from` up to, not including, `to`: every one, or the n-th. */
function weekdaysIn(from: Date, to: Date, days: RuleDay[]): Date[] {
  const found = new Map<number, Date>()
  for (const { ordinal, weekday } of days) {
    const all: Date[] = []
    const first = new Date(from.getFullYear(), from.getMonth(), from.getDate())
    first.setDate(first.getDate() + ((weekday - first.getDay() + 7) % 7))
    for (
      let day = first;
      day < to;
      day = new Date(day.getFullYear(), day.getMonth(), day.getDate() + 7)
    ) {
      all.push(day)
    }
    const picked = ordinal === null ? all : [all[ordinal > 0 ? ordinal - 1 : all.length + ordinal]]
    for (const day of picked) if (day) found.set(day.getTime(), day)
  }
  return [...found.values()].sort((a, b) => a.getTime() - b.getTime())
}

/** The days of the rule in its `index`-th period after the one `start` is in. */
function daysOfPeriod(rule: Rule, start: Date, index: number): Date[] {
  const step = index * rule.interval
  const [year, month, date] = [start.getFullYear(), start.getMonth(), start.getDate()]
  if (rule.freq === 'DAILY') {
    const day = new Date(year, month, date + step)
    const named = rule.days.length === 0 || rule.days.some((d) => d.weekday === day.getDay())
    return named ? [day] : []
  }
  if (rule.freq === 'WEEKLY') {
    // A week starts on Monday, as RFC 5545 has it without WKST.
    const monday = new Date(year, month, date - ((start.getDay() + 6) % 7) + step * 7)
    const named = rule.days.length > 0 ? rule.days.map((d) => d.weekday) : [start.getDay()]
    return [...new Set(named)]
      .map((weekday) => (weekday + 6) % 7)
      .sort((a, b) => a - b)
      .map((offset) => new Date(monday.getFullYear(), monday.getMonth(), monday.getDate() + offset))
  }
  if (rule.freq === 'MONTHLY') {
    const first = new Date(year, month + step, 1)
    if (rule.days.length > 0) {
      return weekdaysIn(first, new Date(first.getFullYear(), first.getMonth() + 1, 1), rule.days)
    }
    // A month without that day (the 31st, 29 February) has no occurrence.
    const day = new Date(first.getFullYear(), first.getMonth(), date)
    return day.getMonth() === first.getMonth() ? [day] : []
  }
  if (rule.days.length > 0) {
    return weekdaysIn(new Date(year + step, 0, 1), new Date(year + step + 1, 0, 1), rule.days)
  }
  const day = new Date(year + step, month, date)
  return day.getMonth() === month ? [day] : []
}

/** How many periods lie surely before `day`, so a rule years old is not walked day by day. */
function periodsBefore(rule: Rule, start: Date, day: Date): number {
  const months = (day.getFullYear() - start.getFullYear()) * 12 + day.getMonth() - start.getMonth()
  const passed = {
    DAILY: daysBetween(start, day),
    WEEKLY: daysBetween(start, day) / 7,
    MONTHLY: months,
    YEARLY: months / 12,
  }[rule.freq]
  return Math.max(0, Math.floor(passed / rule.interval) - 1)
}

/**
 * The occurrence of a date that counts on `now`: the next one that is not
 * over, a running one included. A repeating date whose rule has ended is
 * over and stands at its last occurrence. Days are counted on the clock of
 * this browser, as the board shows them.
 */
export function occurrenceOf(
  start: Date,
  end: Date | null,
  rrule: string | null,
  now: Date
): Occurrence {
  const today = startOfDay(now)
  const length = end ? daysBetween(start, end) : 0
  const at = (day: Date): Occurrence => {
    const from = new Date(
      day.getFullYear(),
      day.getMonth(),
      day.getDate(),
      start.getHours(),
      start.getMinutes(),
      start.getSeconds()
    )
    const to = end
      ? new Date(
          day.getFullYear(),
          day.getMonth(),
          day.getDate() + length,
          end.getHours(),
          end.getMinutes(),
          end.getSeconds()
        )
      : null
    return { start: from, end: to, over: startOfDay(to ?? from) < today }
  }

  const first: Occurrence = { start, end, over: startOfDay(end ?? start) < today }
  const rule = rrule ? ruleOf(rrule) : null
  if (!rule || !first.over) return first

  let last = first
  let seen = 1
  // The count needs every occurrence from the first; without one, start near today.
  const target = rule.until && rule.until < today ? rule.until : today
  const skip =
    rule.count === null
      ? periodsBefore(
          rule,
          start,
          new Date(target.getFullYear(), target.getMonth(), target.getDate() - length)
        )
      : 0
  for (let index = skip; index < skip + MAX_PERIODS; index++) {
    for (const day of daysOfPeriod(rule, start, index)) {
      const next = at(day)
      if (next.start <= start) continue
      if (rule.count !== null && seen >= rule.count) return last
      if (rule.until && next.start > rule.until) return last
      seen++
      if (!next.over) return next
      last = next
    }
  }
  return last
}
