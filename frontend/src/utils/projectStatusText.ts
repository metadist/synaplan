import type { BoardItem } from '@/services/api/projectBoardApi'
import { boardClockText, boardDayText } from '@/utils/projectBoardDay'

/** One piece of a project's written status: plain words, or words that lead to an item. */
export interface StatusPart {
  text: string
  item?: BoardItem
}

export type Translate = (key: string, named?: Record<string, unknown>, plural?: number) => string

const MARKER = /\[\[(item|since|on):([^\]|]*)(?:\|([^\]]*))?\]\]/g
const LANGUAGE = /^\[\[lang:([a-z]{2})\]\]/
const DAY = /^(\d{4})-(\d{2})-(\d{2})$/
const DAY_MS = 24 * 60 * 60 * 1000
/** Turkish hangs "tarihinde" on a date: that reads with a date, not with "tomorrow". */
const DATE_NOUN = /^\s+tarih/iu

function startOfDay(date: Date): number {
  return new Date(date.getFullYear(), date.getMonth(), date.getDate()).getTime()
}

/** Whole days from one day to another, in the time of the screen. */
function daysBetween(from: Date, to: Date): number {
  return Math.round((startOfDay(to) - startOfDay(from)) / DAY_MS)
}

/** A day without a time is the same day wherever it is read. */
function dayOf(value: string): Date | null {
  const match = DAY.exec(value)
  if (!match) return null
  const date = new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3]))
  return date.getDate() === Number(match[3]) ? date : null
}

function longDay(date: Date, locale: string, now: Date): string {
  return new Intl.DateTimeFormat(locale, {
    weekday: 'long',
    day: 'numeric',
    month: 'long',
    year: date.getFullYear() === now.getFullYear() ? undefined : 'numeric',
  }).format(date)
}

/** "for four days": counted from today, so the words are right on every day they are read. */
function sinceText(value: string, now: Date, t: Translate): string {
  const from = dayOf(value)
  if (!from) return ''
  const days = daysBetween(from, now)
  return days < 1
    ? t('projects.status.sinceToday')
    : t('projects.status.sinceDays', { count: days }, days)
}

/** "tomorrow at 10:00": the day as a word when it is near, and the time when the marker has one. */
function onText(value: string, now: Date, locale: string, t: Translate, dated: boolean): string {
  const timed = value.includes('T')
  const date = timed ? new Date(value) : dayOf(value)
  if (!date || Number.isNaN(date.getTime())) return ''
  const away = daysBetween(now, date)
  const word = away === 0 ? 'today' : away === 1 ? 'tomorrow' : away === -1 ? 'yesterday' : null
  const near = dated ? null : word
  const day = near
    ? t(`projects.status.${near}`)
    : t('projects.status.onDay', { day: longDay(date, locale, now) })
  return timed ? t('projects.status.atTime', { day, time: boardClockText(date, locale) }) : day
}

/** A phrase that opens a sentence starts with a capital letter. */
function fitted(phrase: string, before: string, locale: string): string {
  if (phrase === '' || !/(^|[.!?…]\s+)$/.test(before)) return phrase
  const letter = [...phrase][0]
  return letter.toLocaleUpperCase(locale) + phrase.slice(letter.length)
}

/** The words a phrase of this kind can start with: "on", or "since" and "for". */
function leadWords(kind: string, locale: string, t: Translate): string[] {
  const phrases =
    kind === 'since'
      ? [t('projects.status.sinceToday'), t('projects.status.sinceDays', { count: 2 }, 2)]
      : [t('projects.status.onDay', { day: '0' })]
  return phrases.flatMap((phrase) => {
    const word = /^(\p{L}+)\s/u.exec(phrase)?.[1]
    return word ? [word.toLocaleLowerCase(locale)] : []
  })
}

/**
 * The text before a marker, without a word of time the model wrote there
 * although the phrase brings its own: "since" before "for 4 days", "on"
 * before "tomorrow".
 */
function withoutLead(before: string, kind: string, locale: string, t: Translate): string {
  const last = /(\p{L}+)\s+$/u.exec(before)
  return last && leadWords(kind, locale, t).includes(last[1].toLocaleLowerCase(locale))
    ? before.slice(0, -last[0].length)
    : before
}

/**
 * The language a status is written in: the server names it before the
 * text. The time words are put into that language, whatever the language
 * of the page, so a sentence does not change its language midway.
 */
export function statusLanguage(text: string): string | null {
  return LANGUAGE.exec(text)?.[1] ?? null
}

/**
 * A project's written status for the page. The server stores it with
 * markers instead of time words; they are put into words here, at the
 * moment of reading. Words that name an item lead to it while it is an
 * open task or date of the list; otherwise they are plain words.
 */
export function statusParts(
  stored: string,
  items: BoardItem[],
  now: Date,
  locale: string,
  t: Translate
): StatusPart[] {
  const text = stored.replace(LANGUAGE, '')
  const parts: StatusPart[] = []
  let plain = ''
  let read = ''
  let at = 0
  const flush = (): void => {
    if (plain !== '') parts.push({ text: plain })
    plain = ''
  }
  for (const match of text.matchAll(MARKER)) {
    const [whole, kind, value, words] = match
    const between = text.slice(at, match.index)
    plain += between
    read += between
    at = match.index + whole.length
    if (kind === 'item') {
      const item = items.find((other) => other.id === value)
      const linked = item && item.state === 'open' && (item.kind === 'task' || item.kind === 'date')
      if (linked && words) {
        flush()
        parts.push({ text: words, item })
      } else {
        plain += words ?? ''
      }
      read += words ?? ''
      continue
    }
    const kept = withoutLead(plain, kind, locale, t)
    read = read.slice(0, read.length - (plain.length - kept.length))
    plain = kept
    const phrase = fitted(
      kind === 'since'
        ? sinceText(value, now, t)
        : onText(value, now, locale, t, DATE_NOUN.test(text.slice(at))),
      read,
      locale
    )
    plain += phrase
    read += phrase
  }
  plain += text.slice(at)
  flush()
  return parts
}

/** "As of today, 14:05.": when the status was written. */
export function statusAsOfText(at: Date, now: Date, locale: string, t: Translate): string {
  const time = boardClockText(at, locale)
  return daysBetween(at, now) === 0
    ? t('projects.status.asOfToday', { time })
    : t('projects.status.asOf', { day: boardDayText(at, locale, now), time })
}
