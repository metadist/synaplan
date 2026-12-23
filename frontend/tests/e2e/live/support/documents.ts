/**
 * The file formats the live checks read and write, with Node's own modules:
 * a docx is a ZIP, an .ics is text, and a one-page PDF is a few objects. And
 * what a check looks for in a text: a planted number, postal codes.
 */
import { randomInt } from 'crypto'
import zlib from 'zlib'
import { LiveStop } from './results'

/** A one-page PDF with the given lines as selectable text (Latin-1). */
export function pdfWithText(lines: string[]): Buffer {
  const escaped = lines.map((line) =>
    [...line]
      .map((char) => {
        const code = char.charCodeAt(0)
        if (char === '\\' || char === '(' || char === ')') return `\\${char}`
        if (code < 0x80) return char
        // WinAnsi matches Latin-1 for the umlauts; anything beyond has no glyph here.
        return code <= 0xff ? `\\${code.toString(8).padStart(3, '0')}` : '?'
      })
      .join('')
  )
  const text = ['BT', '/F1 12 Tf', '72 770 Td', '16 TL']
    .concat(escaped.map((line) => `(${line}) Tj T*`))
    .concat('ET')
    .join('\n')

  const objects = [
    '<< /Type /Catalog /Pages 2 0 R >>',
    '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
    '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
    `<< /Length ${Buffer.byteLength(text, 'latin1')} >>\nstream\n${text}\nendstream`,
    '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
  ]

  let body = '%PDF-1.4\n'
  const offsets: number[] = []
  objects.forEach((object, index) => {
    offsets.push(Buffer.byteLength(body, 'latin1'))
    body += `${index + 1} 0 obj\n${object}\nendobj\n`
  })
  const xrefAt = Buffer.byteLength(body, 'latin1')
  body += `xref\n0 ${objects.length + 1}\n0000000000 65535 f \n`
  for (const offset of offsets) body += `${String(offset).padStart(10, '0')} 00000 n \n`
  body += `trailer\n<< /Size ${objects.length + 1} /Root 1 0 R >>\nstartxref\n${xrefAt}\n%%EOF\n`
  return Buffer.from(body, 'latin1')
}

/** The entries of a ZIP archive, by name. Throws when the archive is not valid. */
export function unzip(archive: Buffer): Map<string, Buffer> {
  const END_SIGNATURE = 0x06054b50
  const ENTRY_SIGNATURE = 0x02014b50
  let end = archive.length - 22
  while (end >= 0 && archive.readUInt32LE(end) !== END_SIGNATURE) end--
  if (end < 0) throw new Error('not a ZIP archive: no end record')

  const count = archive.readUInt16LE(end + 10)
  let cursor = archive.readUInt32LE(end + 16)
  const entries = new Map<string, Buffer>()
  for (let index = 0; index < count; index++) {
    if (archive.readUInt32LE(cursor) !== ENTRY_SIGNATURE) {
      throw new Error('not a ZIP archive: broken directory')
    }
    const method = archive.readUInt16LE(cursor + 10)
    const compressedSize = archive.readUInt32LE(cursor + 20)
    const nameLength = archive.readUInt16LE(cursor + 28)
    const extraLength = archive.readUInt16LE(cursor + 30)
    const commentLength = archive.readUInt16LE(cursor + 32)
    const localAt = archive.readUInt32LE(cursor + 42)
    const name = archive.toString('utf8', cursor + 46, cursor + 46 + nameLength)

    const dataAt =
      localAt + 30 + archive.readUInt16LE(localAt + 26) + archive.readUInt16LE(localAt + 28)
    const data = archive.subarray(dataAt, dataAt + compressedSize)
    if (method === 0) entries.set(name, data)
    else if (method === 8) entries.set(name, zlib.inflateRawSync(data))
    else throw new Error(`ZIP entry ${name} uses method ${method}`)

    cursor += 46 + nameLength + extraLength + commentLength
  }
  return entries
}

/**
 * The text of a WordprocessingML part: what the text runs of each paragraph
 * hold, joined, one line per paragraph. Word splits a word over several runs;
 * joining them makes it whole again. A table cell is a paragraph of its own,
 * and a break or a tab inside a paragraph (`<w:br/>`, `<w:tab/>`) keeps its
 * place, so "Str. 12" and "50823 Köln" on two lines stay two numbers.
 */
function wordText(xml: string): string {
  return xml
    .replace(/<w:(?:br|cr)(?:\s[^>]*)?\/>/g, '<w:t>\n</w:t>')
    .replace(/<w:tab\/>/g, '<w:t>\t</w:t>')
    .split('</w:p>')
    .map((paragraph) =>
      [...paragraph.matchAll(/<w:t(?:\s[^>]*)?>([^<]*)<\/w:t>/g)].map((run) => run[1]).join('')
    )
    .filter((line) => line !== '')
    .join('\n')
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&quot;/g, '"')
    .replace(/&apos;/g, "'")
    .replace(/&amp;/g, '&')
}

/**
 * The text of a Word document. Fails the check when the file is not a docx:
 * a ZIP with the content types part and the main document part.
 */
export function docxText(file: Buffer): string {
  let entries: Map<string, Buffer>
  try {
    entries = unzip(file)
  } catch (cause) {
    throw new LiveStop('fail', 'wrong_content', `the download is not a docx: ${String(cause)}`)
  }
  const main = entries.get('word/document.xml')
  if (!entries.has('[Content_Types].xml') || !main) {
    throw new LiveStop('fail', 'wrong_content', 'the download is a ZIP without a Word document')
  }
  return wordText(main.toString('utf8'))
}

/** Formats a check reads as they are. */
const TEXT_FORMATS = ['txt', 'md', 'markdown', 'csv', 'html', 'htm', 'json']

/**
 * The text of a file the installation stored, by its extension: a Word
 * document through `docxText`, a text format as it is. Null for a format the
 * suite cannot read, such as a PDF or a spreadsheet.
 */
export function fileText(name: string, content: Buffer): string | null {
  const dot = name.lastIndexOf('.')
  const extension = dot < 0 ? '' : name.slice(dot + 1).toLowerCase()
  if (extension === 'docx') return docxText(content)
  return TEXT_FORMATS.includes(extension) ? content.toString('utf8') : null
}

/** Digits as written, without the separators a model likes to add to a number. */
export function plainDigits(text: string): string {
  return text.replace(/(?<=\d)[.,'\s](?=\d)/g, '')
}

/** Postal codes of Köln, the first and the last. */
const COLOGNE_POSTAL_CODES = [50667, 51149]

/**
 * How many addresses in Köln a text names, counted by their postal code,
 * repeats included: two shops may share one. Neither the code nor the range
 * stands in the sentence the suite sends.
 */
export function colognePostalCodes(text: string): number {
  const [first, last] = COLOGNE_POSTAL_CODES
  return [...text.matchAll(/(?<!\d)5[01]\d{3}(?!\d)/g)]
    .map((match) => Number(match[0]))
    .filter((code) => code >= first && code <= last).length
}

interface WallTime {
  year: number
  month: number
  day: number
  hour: number
  minute: number
}

function wallTimeIn(timeZone: string, instant: Date): WallTime {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone,
    hourCycle: 'h23',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
  }).formatToParts(instant)
  const part = (type: string): number => Number(parts.find((entry) => entry.type === type)?.value)
  return {
    year: part('year'),
    month: part('month'),
    day: part('day'),
    hour: part('hour'),
    minute: part('minute'),
  }
}

/** The instant at which a clock in the time zone shows the given wall time. */
export function wallTimeToInstant(wall: WallTime, timeZone: string): Date {
  const asUtc = Date.UTC(wall.year, wall.month - 1, wall.day, wall.hour, wall.minute)
  const offsetAt = (instant: number): number => {
    const shown = wallTimeIn(timeZone, new Date(instant))
    return Date.UTC(shown.year, shown.month - 1, shown.day, shown.hour, shown.minute) - instant
  }
  // The zone's offset is read at a first guess and again at the result: the
  // two differ on the day the zone moves its clock.
  return new Date(asUtc - offsetAt(asUtc - offsetAt(asUtc)))
}

/** The zone the suite's browser runs in; an account without a zone of its own uses it. */
export const BROWSER_ZONE = 'Europe/Berlin'

function knownZone(name: string | undefined, fallback: string): string {
  if (!name) return fallback
  try {
    new Intl.DateTimeFormat('en-CA', { timeZone: name })
    return name
  } catch {
    return fallback
  }
}

/**
 * The day `days` after today (before it when negative) at the given hour, as
 * people in the time zone count days.
 */
export function dayAt(days: number, hour: number, timeZone: string, now = new Date()): Date {
  const today = wallTimeIn(timeZone, now)
  const day = new Date(Date.UTC(today.year, today.month - 1, today.day + days))
  return wallTimeToInstant(
    {
      year: day.getUTCFullYear(),
      month: day.getUTCMonth() + 1,
      day: day.getUTCDate(),
      hour,
      minute: 0,
    },
    timeZone
  )
}

/** Tomorrow at the given hour, as people in the time zone count days. */
export function tomorrowAt(hour: number, timeZone: string, now = new Date()): Date {
  return dayAt(1, hour, timeZone, now)
}

export interface CalendarEvent {
  summary: string
  start: Date
}

/**
 * The events of an iCalendar text. A start without a zone of its own, or
 * with one this runtime does not know, is read in `fallbackZone`.
 */
export function calendarEvents(ics: string, fallbackZone: string): CalendarEvent[] {
  // A long line continues on the next one after a line break and a space.
  const lines = ics.replace(/\r?\n[ \t]/g, '').split(/\r?\n/)
  const events: CalendarEvent[] = []
  let current: { summary: string; start: Date | null } | null = null
  for (const line of lines) {
    if (line === 'BEGIN:VEVENT') current = { summary: '', start: null }
    else if (line === 'END:VEVENT') {
      if (current?.start) events.push({ summary: current.summary, start: current.start })
      current = null
    } else if (current && line.startsWith('SUMMARY')) {
      current.summary = line.slice(line.indexOf(':') + 1)
    } else if (current && line.startsWith('DTSTART')) {
      const match =
        /^DTSTART(?:;[^:]*?TZID=([^;:]+))?[^:]*:(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})\d{2}(Z?)$/.exec(
          line
        )
      if (!match) continue
      const wall = {
        year: Number(match[2]),
        month: Number(match[3]),
        day: Number(match[4]),
        hour: Number(match[5]),
        minute: Number(match[6]),
      }
      current.start =
        match[7] === 'Z'
          ? new Date(Date.UTC(wall.year, wall.month - 1, wall.day, wall.hour, wall.minute))
          : wallTimeToInstant(wall, knownZone(match[1]?.replace(/"/g, ''), fallbackZone))
    }
  }
  return events
}

/** A short random word the model has no reason to know or to change. */
export function plantedWord(): string {
  const letters = 'bcdfghjkmnpqrstvwxz'
  let word = ''
  for (let index = 0; index < 8; index++) {
    word += letters[randomInt(letters.length)]
  }
  return word
}

/** A random six-digit number, never starting with zero. */
export function plantedNumber(): string {
  return String(randomInt(100000, 1000000))
}
