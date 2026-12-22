import { describe, expect, it } from 'vitest'
import { occurrenceOf } from '@/utils/projectBoardRepeat'

/** Monday 21 December 2026, 14:00 local time. */
const NOW = new Date(2026, 11, 21, 14, 0)
const day = (year: number, month: number, date: number, hour = 0, minute = 0) =>
  new Date(year, month - 1, date, hour, minute)
const text = (date: Date | null) =>
  date
    ? `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}` +
      (date.getHours() || date.getMinutes()
        ? ` ${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`
        : '')
    : null

function next(start: Date, rrule: string | null, end: Date | null = null, now = NOW) {
  const at = occurrenceOf(start, end, rrule, now)
  return [text(at.start), at.over]
}

describe('the occurrence of a date that counts today', () => {
  it('is the date itself when it does not repeat', () => {
    expect(next(day(2026, 12, 24), null)).toEqual(['2026-12-24', false])
    expect(next(day(2026, 12, 20), null)).toEqual(['2026-12-20', true])
    expect(next(day(2026, 12, 19), null, day(2026, 12, 22))).toEqual(['2026-12-19', false])
  })

  it('is the first one while that has not passed', () => {
    expect(next(day(2027, 1, 6, 18), 'FREQ=WEEKLY')).toEqual(['2027-01-06 18:00', false])
  })

  it('is the next day of the week, at the same time of day', () => {
    // Wednesday 2 December, 18:00, every week: the 23rd comes next.
    expect(next(day(2026, 12, 2, 18), 'FREQ=WEEKLY')).toEqual(['2026-12-23 18:00', false])
    expect(next(day(2026, 11, 2), 'FREQ=WEEKLY;BYDAY=MO')).toEqual(['2026-12-21', false])
    expect(next(day(2026, 11, 2), 'FREQ=WEEKLY;BYDAY=MO,TH')).toEqual(['2026-12-21', false])
    expect(next(day(2026, 11, 3), 'FREQ=WEEKLY;BYDAY=TU,TH')).toEqual(['2026-12-22', false])
  })

  it('still counts today, also when the hour has passed', () => {
    expect(next(day(2026, 12, 7, 9), 'FREQ=WEEKLY')).toEqual(['2026-12-21 09:00', false])
  })

  it('keeps the rhythm of every second or third time', () => {
    expect(next(day(2026, 12, 9), 'FREQ=WEEKLY;INTERVAL=2')).toEqual(['2026-12-23', false])
    expect(next(day(2026, 12, 16), 'FREQ=WEEKLY;INTERVAL=2')).toEqual(['2026-12-30', false])
    expect(next(day(2026, 12, 1), 'FREQ=DAILY;INTERVAL=3')).toEqual(['2026-12-22', false])
    expect(next(day(2026, 6, 15), 'FREQ=MONTHLY;INTERVAL=3')).toEqual(['2027-03-15', false])
  })

  it('reads every day, also only on the named days', () => {
    expect(next(day(2020, 1, 1, 7, 30), 'FREQ=DAILY')).toEqual(['2026-12-21 07:30', false])
    expect(next(day(2026, 12, 1), 'FREQ=DAILY;BYDAY=SA,SU')).toEqual(['2026-12-26', false])
  })

  it('reads every month: the same day, the n-th or the last day of the week', () => {
    expect(next(day(2026, 10, 5), 'FREQ=MONTHLY')).toEqual(['2027-01-05', false])
    expect(next(day(2026, 10, 28), 'FREQ=MONTHLY')).toEqual(['2026-12-28', false])
    expect(next(day(2026, 11, 3), 'FREQ=MONTHLY;BYDAY=1TU')).toEqual(['2027-01-05', false])
    expect(next(day(2026, 11, 27), 'FREQ=MONTHLY;BYDAY=-1FR')).toEqual(['2026-12-25', false])
  })

  it('leaves out a month or a year without that day', () => {
    // Monday 28 June 2027: the 31st comes in July, not in June.
    expect(next(day(2027, 1, 31), 'FREQ=MONTHLY', null, day(2027, 6, 28))).toEqual([
      '2027-07-31',
      false,
    ])
    expect(next(day(2024, 2, 29), 'FREQ=YEARLY')).toEqual(['2028-02-29', false])
  })

  it('reads every year', () => {
    expect(next(day(1990, 12, 24), 'FREQ=YEARLY')).toEqual(['2026-12-24', false])
    expect(next(day(1990, 3, 1), 'FREQ=YEARLY')).toEqual(['2027-03-01', false])
    expect(next(day(2020, 1, 6), 'FREQ=YEARLY;BYDAY=1MO')).toEqual(['2027-01-04', false])
  })

  it('moves the end along with the start', () => {
    const at = occurrenceOf(day(2026, 12, 2, 18), day(2026, 12, 2, 19), 'FREQ=WEEKLY', NOW)
    expect([text(at.start), text(at.end)]).toEqual(['2026-12-23 18:00', '2026-12-23 19:00'])

    const trip = occurrenceOf(day(2026, 6, 19), day(2026, 6, 22), 'FREQ=MONTHLY', NOW)
    expect([text(trip.start), text(trip.end), trip.over]).toEqual([
      '2026-12-19',
      '2026-12-22',
      false,
    ])
  })

  it('is over at its last occurrence once the count is used up or the last day has passed', () => {
    expect(next(day(2026, 11, 2), 'FREQ=WEEKLY;COUNT=3')).toEqual(['2026-11-16', true])
    expect(next(day(2026, 11, 2), 'FREQ=WEEKLY;COUNT=1')).toEqual(['2026-11-02', true])
    expect(next(day(2026, 11, 2), 'FREQ=WEEKLY;COUNT=8')).toEqual(['2026-12-21', false])
    expect(next(day(2026, 11, 2), 'FREQ=WEEKLY;UNTIL=20261130')).toEqual(['2026-11-30', true])
    expect(next(day(2026, 11, 2), 'FREQ=WEEKLY;UNTIL=20261221')).toEqual(['2026-12-21', false])
    // An end with a time of day is a moment: the occurrence at that moment still counts.
    const until = (moment: Date) => moment.toISOString().replace(/[-:]|\.\d{3}/g, '')
    expect(next(day(2026, 11, 2, 10), `FREQ=WEEKLY;UNTIL=${until(day(2026, 12, 21, 10))}`)).toEqual(
      ['2026-12-21 10:00', false]
    )
    expect(
      next(day(2026, 11, 2, 10), `FREQ=WEEKLY;UNTIL=${until(day(2026, 12, 21, 9, 59))}`)
    ).toEqual(['2026-12-14 10:00', true])
  })

  it('shows a rule it cannot read as the date was stored', () => {
    expect(next(day(2026, 12, 2), 'FREQ=HOURLY')).toEqual(['2026-12-02', true])
    expect(next(day(2026, 12, 2), 'nonsense')).toEqual(['2026-12-02', true])
  })

  it('ends a rule that names a day that never comes', () => {
    // Every seventh day from a Monday is a Monday, never a Tuesday.
    expect(next(day(2026, 11, 2), 'FREQ=DAILY;INTERVAL=7;BYDAY=TU')).toEqual(['2026-11-02', true])
  })

  it('keeps the time on the clock over a change of the clocks', () => {
    // Every week at 18:00 from October; in a zone with summer time the UTC hour moves, the clock does not.
    const at = occurrenceOf(day(2026, 10, 7, 18), null, 'FREQ=WEEKLY', NOW)
    expect(text(at.start)).toBe('2026-12-23 18:00')
  })
})
