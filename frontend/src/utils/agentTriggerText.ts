import type { AgentDraft } from '@/services/api/agentsApi'

type Translate = (key: string, named?: Record<string, unknown>) => string
export type TriggerEvent = AgentDraft['triggers']['events'][number]
export type TriggerSchedule = AgentDraft['triggers']['schedules'][number]

export const WEEKDAYS = [
  'sunday',
  'monday',
  'tuesday',
  'wednesday',
  'thursday',
  'friday',
  'saturday',
] as const

export type ScheduleTime = {
  unit: 'hour' | 'day' | 'weekday' | 'week' | 'month'
  /** The weekday in English, or the day of the month. */
  on: string
  /** HH:MM. Of an hourly schedule only the minute counts. */
  at: string
}

const CRON = /^(\d{1,2}) (\*|\d{1,2}) (\*|\d{1,2}) \* (\*|1-5|[0-7])$/

/** The choices of the schedule form a cron line stands for. Null when it is none of them. */
function timeOfCron(cron: string): ScheduleTime | null {
  const match = CRON.exec(cron.trim())
  if (!match) return null
  const [, minute, hour, monthDay, weekday] = match
  if (hour === '*') {
    if (monthDay !== '*' || weekday !== '*') return null
    return { unit: 'hour', on: '', at: `00:${minute.padStart(2, '0')}` }
  }
  const at = `${hour.padStart(2, '0')}:${minute.padStart(2, '0')}`
  if (monthDay !== '*') return weekday === '*' ? { unit: 'month', on: monthDay, at } : null
  if (weekday === '*') return { unit: 'day', on: '', at }
  if (weekday === '1-5') return { unit: 'weekday', on: '', at }
  return { unit: 'week', on: WEEKDAYS[Number(weekday) % 7], at }
}

/**
 * When a schedule runs, in the choices of the form. A schedule the form just
 * made has no cron line yet, and one from a template has nothing else.
 */
export function scheduleTime(item: TriggerSchedule): ScheduleTime | null {
  const every = item.every as { unit?: string; on?: string; at?: string } | undefined
  const at = every?.at ?? '08:00'
  switch (every?.unit) {
    case 'hour':
      return { unit: 'hour', on: '', at }
    case 'day':
      return { unit: 'day', on: '', at }
    case 'weekday':
      return { unit: 'weekday', on: '', at }
    case 'week':
      return { unit: 'week', on: WEEKDAYS.find((day) => day === every.on) ?? 'monday', at }
    case 'month':
      return { unit: 'month', on: /^\d+$/.test(every.on ?? '') ? String(every.on) : '1', at }
    default:
      return typeof item.cron === 'string' ? timeOfCron(item.cron) : null
  }
}

function timeSentence(time: ScheduleTime, t: Translate): string {
  switch (time.unit) {
    case 'hour':
      return t('assistants.triggers.everyHour')
    case 'day':
      return t('assistants.triggers.sentenceDaily', { at: time.at })
    case 'weekday':
      return t('assistants.triggers.sentenceWeekdays', { at: time.at })
    case 'week':
      return t('assistants.triggers.sentenceWeekly', {
        day: t(`assistants.triggers.${time.on}`),
        at: time.at,
      })
    case 'month':
      return t('assistants.triggers.sentenceMonthly', { day: time.on, at: time.at })
  }
}

/** "Every day at 07:00", without a full stop. */
export function scheduleSentence(item: TriggerSchedule, t: Translate): string {
  const time = scheduleTime(item)
  return time
    ? timeSentence(time, t)
    : t('assistants.triggers.sentenceSchedule', {
        name: String(item.name ?? item.instruction ?? ''),
      })
}

/** The same for the cron line of a task. Null for one the schedule form cannot make. */
export function cronSentence(cron: string, t: Translate): string | null {
  const time = timeOfCron(cron)
  return time ? timeSentence(time, t) : null
}

/** "Every day at 07:00. You get the result by email." */
export function scheduleLine(item: TriggerSchedule, t: Translate): string {
  const result = item.delivery === 'email' ? 'resultEmail' : 'resultChat'
  return `${scheduleSentence(item, t)}. ${t(`assistants.activate.${result}`)}`
}

/** When a schedule runs next, in its own time zone, so that it is the hour its sentence names. */
export function nextRunLine(
  iso: string | null,
  zone: unknown,
  locale: string,
  t: Translate
): string {
  if (!iso) return ''
  const options: Intl.DateTimeFormatOptions = {
    weekday: 'long',
    day: 'numeric',
    month: 'long',
    hour: '2-digit',
    minute: '2-digit',
  }
  const date = new Date(iso)
  if (Number.isNaN(date.getTime())) return t('assistants.activate.nextRun', { when: iso })
  let when: string
  try {
    when = date.toLocaleString(locale, { ...options, timeZone: String(zone ?? '') || undefined })
  } catch {
    when = date.toLocaleString(locale, options)
  }
  return t('assistants.activate.nextRun', { when })
}

const MAX_NAME_LENGTH = 70

/** What the task of a schedule is called: the first sentence of what it is asked, never cut inside a word. */
export function scheduleName(instruction: string, maxLength = MAX_NAME_LENGTH): string {
  const line = instruction.trim().split('\n')[0].replace(/\s+/g, ' ').trim()
  // A short word before the dot is an abbreviation ("Dr.", "z. B."), not the end.
  const end = line.search(/(?<=\p{L}{4})[.!?…](\s|$)/u)
  const sentence = end === -1 ? line : line.slice(0, end)
  if (sentence.length <= maxLength) return sentence
  const space = sentence.lastIndexOf(' ', maxLength - 1)
  return `${sentence.slice(0, space > 0 ? space : maxLength - 1).replace(/[\s,;:–-]+$/, '')}…`
}

const MAX_SUGGESTION_LENGTH = 40

/** A name for an agent from the first words of what it should do. */
export function suggestAgentName(task: string): string {
  const words = scheduleName(task, MAX_SUGGESTION_LENGTH)
  // Cut short, it does not end on "of", "the" or a comma.
  const name = words.endsWith('…')
    ? words.slice(0, -1).replace(/(?:[\s,;:–-]+\p{L}{1,3})*[\s,;:–-]*$/u, '')
    : words
  return name.charAt(0).toLocaleUpperCase() + name.slice(1)
}

/** The id a schedule or an event keeps for as long as the agent has it. */
export function newTriggerId(prefix: string): string {
  return `${prefix}-${Math.random().toString(36).slice(2, 8)}`
}

/** What the agent reacts to, without a full stop. `place` is the name of its mailbox or widget. */
export function eventSentence(
  event: TriggerEvent,
  slug: string,
  place: string,
  t: Translate
): string {
  switch (event.kind) {
    case 'mail':
      return t('assistants.triggers.sentenceMail', { mailbox: place || '…' })
    case 'widget':
      return t('assistants.triggers.sentenceWidget', { widget: place || '…' })
    case 'whatsapp':
      return t('assistants.triggers.sentenceWhatsapp')
    case 'api':
      return t('assistants.triggers.sentenceApi', { slug })
    case 'mcp':
      return t('assistants.triggers.sentenceMcp')
    case 'desktop':
      return t('assistants.triggers.sentenceDesktop')
    default:
      return t('assistants.triggers.sentenceEvent')
  }
}

/** Which mails start it: "From: ada@example.org · Containing: invoice". Empty when every mail does. */
export function mailFilter(event: TriggerEvent, t: Translate): string {
  const say = (label: string, words: string[] | undefined): string[] =>
    words?.length ? [`${t(`assistants.triggers.${label}`)}: ${words.join(', ')}`] : []

  return [...say('from', event.rule?.from), ...say('containing', event.rule?.contains)].join(' · ')
}

export type TestMessage = { text: string; searches: boolean }

/**
 * What the agent can be tried with, the most telling one first: what a schedule
 * asks for, then the questions suggested to the people who chat with it. A
 * scheduled run always looks things up, so its test does too.
 */
export function testMessages(draft: AgentDraft | undefined): TestMessage[] {
  if (!draft) return []
  const online = draft.tools.internet !== false
  const asked = draft.triggers.schedules
    .filter((item) => item.enabled !== false)
    .map((item) => ({ text: String(item.instruction ?? '').trim(), searches: online }))
  const starters = (draft.behaviour.starterPrompts ?? []).map((text) => ({
    text: text.trim(),
    searches: false,
  }))
  const seen = new Set<string>()
  return [...asked, ...starters].filter(({ text }) => {
    if (text === '' || seen.has(text)) return false
    seen.add(text)
    return true
  })
}
