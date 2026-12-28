import type { ProjectSourceItem } from '@/services/api/projectsApi'

/** The browser sends a drop in requests of this many files. */
export const UPLOAD_BATCH = 20

/** A group's name is one line of at most this many characters. */
export const GROUP_MAX = 64

export interface ProjectFileGroup {
  /** The group's name; `null` is the section "Other". */
  name: string | null
  files: ProjectSourceItem[]
}

export type ProjectPreviewKind = 'mail' | 'page' | 'image' | 'video' | 'audio' | 'pdf' | 'text'

const IMAGE = new Set(['png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp', 'heic', 'heif', 'avif'])
const VIDEO = new Set(['mp4', 'mov', 'webm', 'mkv', 'avi', 'm4v'])
const AUDIO = new Set(['mp3', 'wav', 'm4a', 'ogg', 'opus', 'flac', 'aac'])
const PDF_VIEW = new Set(['pdf', 'doc', 'docx', 'ppt', 'pptx', 'xls', 'xlsx', 'odt', 'ods', 'odp'])
const PAGE = new Set(['html', 'htm', 'svg'])
const MAIL = new Set(['eml', 'msg'])

export function extensionOf(name: string): string {
  const dot = name.lastIndexOf('.')
  return dot < 0 ? '' : name.slice(dot + 1).toLowerCase()
}

export function isCalendarFile(name: string): boolean {
  return extensionOf(name) === 'ics'
}

/** How a file opens. A page or an SVG only ever opens in the closed frame. */
export function previewKindOf(file: ProjectSourceItem): ProjectPreviewKind {
  const ext = extensionOf(file.name)
  if (file.mail || MAIL.has(ext)) return 'mail'
  if (PAGE.has(ext)) return 'page'
  if (IMAGE.has(ext)) return 'image'
  if (VIDEO.has(ext)) return 'video'
  if (AUDIO.has(ext)) return 'audio'
  if (file.kind === 'file' && PDF_VIEW.has(ext)) return 'pdf'
  return 'text'
}

export function chunk<T>(items: T[], size: number): T[][] {
  const out: T[][] = []
  for (let i = 0; i < items.length; i += size) out.push(items.slice(i, i + size))
  return out
}

/** `"Dr. Weiss" <weiss@example.org>` → `Dr. Weiss`; a bare address stays. */
export function mailSender(from: string | null | undefined): string {
  const value = (from ?? '').trim()
  // No pattern over the whole header: its length is the sender's choice.
  const open = value.lastIndexOf('<')
  if (open < 0 || !value.endsWith('>')) return value.replace(/[<>]/g, '')
  const name = value.slice(0, open).trim().replace(/^"|"$/g, '').trim()
  return name !== '' ? name : value.slice(open + 1, -1).trim()
}

/**
 * The date a mail was sent, from its stored head (`2026-12-08 10:00 UTC`,
 * as the server writes it). Anything else is not a date the page can show.
 */
export function mailSentAt(value: string | null | undefined): Date | null {
  const match = (value ?? '').trim().match(/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}) UTC$/)
  if (!match) return null
  const [year, month, day, hour, minute] = match.slice(1).map(Number)
  const date = new Date(Date.UTC(year, month - 1, day, hour, minute))
  const exact =
    date.getUTCMonth() === month - 1 &&
    date.getUTCDate() === day &&
    date.getUTCHours() === hour &&
    date.getUTCMinutes() === minute
  return exact ? date : null
}

/** One line, no control characters, at most 64 characters: what the server accepts. */
export function cleanGroupName(raw: string): string {
  return Array.from(raw)
    .filter((ch) => ch.charCodeAt(0) >= 32 && ch.charCodeAt(0) !== 127)
    .join('')
    .replace(/\s+/g, ' ')
    .trim()
    .slice(0, GROUP_MAX)
}

/** The project's group names, sorted for the person's language. */
export function groupNames(files: ProjectSourceItem[], locale?: string): string[] {
  const names = new Set<string>()
  for (const file of files) {
    if (file.group) names.add(file.group)
  }
  return [...names].sort((a, b) => a.localeCompare(b, locale, { sensitivity: 'base' }))
}

function matches(file: ProjectSourceItem, needle: string): boolean {
  const hay = [file.name, file.summary, file.group, file.mail?.from, file.mail?.subject]
  return hay.some((part) => (part ?? '').toLowerCase().includes(needle))
}

/** The files under their groups, named groups first, "Other" last. A search keeps the rows that match. */
export function groupFiles(
  files: ProjectSourceItem[],
  query = '',
  locale?: string
): ProjectFileGroup[] {
  const needle = query.trim().toLowerCase()
  const shown = needle === '' ? files : files.filter((file) => matches(file, needle))
  const groups: ProjectFileGroup[] = groupNames(shown, locale).map((name) => ({
    name,
    files: shown.filter((file) => file.group === name),
  }))
  const other = shown.filter((file) => !file.group)
  if (other.length > 0) groups.push({ name: null, files: other })
  return groups
}

/** The group most of the given files stand in, or `null` when none has one. */
export function commonGroup(files: ProjectSourceItem[]): string | null {
  const counts = new Map<string, number>()
  for (const file of files) {
    if (file.group) counts.set(file.group, (counts.get(file.group) ?? 0) + 1)
  }
  let best: string | null = null
  let bestCount = 0
  for (const [name, count] of counts) {
    if (count > bestCount) {
      best = name
      bestCount = count
    }
  }
  return best
}

export type MailLeftOut = NonNullable<ProjectSourceItem['mail']>['leftOut'][number]

/** How many left-out parts of one reason a row names before it counts the rest. */
const LEFT_OUT_NAMED = 2

/**
 * The parts a mail did not bring into the project, one entry per reason:
 * the first names, and how many parts it stands for in all.
 */
export function leftOutByReason(
  parts: MailLeftOut[]
): { reason: MailLeftOut['reason']; names: string[]; count: number }[] {
  const byReason = new Map<MailLeftOut['reason'], { names: string[]; count: number }>()
  for (const part of parts) {
    const seen = byReason.get(part.reason) ?? { names: [], count: 0 }
    if (seen.names.length < LEFT_OUT_NAMED && !seen.names.includes(part.name)) {
      seen.names.push(part.name)
    }
    seen.count += part.count
    byReason.set(part.reason, seen)
  }
  return [...byReason].map(([reason, entry]) => ({ reason, ...entry }))
}

type Translate = (key: string, named?: Record<string, unknown>, plural?: number) => string

/**
 * Why a file could not be read: the stored reason in the page's language,
 * else the reader's own words.
 */
export function failureTextOf(
  file: ProjectSourceItem,
  t: Translate,
  te: (key: string) => boolean
): string {
  const key = `files.failure.${file.failure}`
  return file.failure && te(key) ? t(key) : (file.reason ?? '')
}

/** What a file did not bring into the project, and why; empty when it brought everything. */
export function missingLineOf(file: ProjectSourceItem, t: Translate): string {
  const missing = ['unreadable', 'tooMany', 'full'].includes(file.calendar ?? '')
  return missing ? t(`projects.calendarFile.${file.calendar}`) : leftOutLineOf(file, t)
}

/** What a mail did not bring into the project, and why; empty when it brought everything. */
export function leftOutLineOf(file: ProjectSourceItem, t: Translate): string {
  const parts = leftOutByReason(file.mail?.leftOut ?? [])
  if (parts.length === 0) return ''
  const list = parts.map(({ reason, names, count }) => {
    const more = count - names.length
    const named = names.join(', ')
    return t(`projects.files.leftOutReason.${reason}`, {
      name: more > 0 ? t('projects.files.leftOutMore', { names: named, n: more }, more) : named,
    })
  })
  return t('projects.files.leftOutLine', { list: list.join('; ') })
}
