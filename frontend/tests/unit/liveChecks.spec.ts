/**
 * What the live suite (tests/e2e/live) accepts as the result of a check, run
 * against right and wrong results without a network: each judgement must turn
 * a wrong result red, not only let a right one pass.
 */
import { describe, expect, it } from 'vitest'
import { colognePostalCodes, docxText, fileText, plainDigits } from '../e2e/live/support/documents'
import {
  SEARCH_INDEX_LAG_MS,
  acceptedVersions,
  namesVersion,
  publishedReleases,
} from '../e2e/live/support/release'

/** A ZIP whose entries are stored as they are, the way a docx can be. */
function zipOf(entries: Record<string, string>): Buffer {
  const locals: Buffer[] = []
  const directory: Buffer[] = []
  let offset = 0
  for (const [name, text] of Object.entries(entries)) {
    const nameBytes = Buffer.from(name, 'utf8')
    const data = Buffer.from(text, 'utf8')
    const local = Buffer.alloc(30)
    local.writeUInt32LE(0x04034b50, 0)
    local.writeUInt32LE(data.length, 18)
    local.writeUInt32LE(data.length, 22)
    local.writeUInt16LE(nameBytes.length, 26)
    const entry = Buffer.alloc(46)
    entry.writeUInt32LE(0x02014b50, 0)
    entry.writeUInt32LE(data.length, 20)
    entry.writeUInt32LE(data.length, 24)
    entry.writeUInt16LE(nameBytes.length, 28)
    entry.writeUInt32LE(offset, 42)
    locals.push(local, nameBytes, data)
    directory.push(entry, nameBytes)
    offset += 30 + nameBytes.length + data.length
  }
  const directorySize = directory.reduce((sum, part) => sum + part.length, 0)
  const end = Buffer.alloc(22)
  end.writeUInt32LE(0x06054b50, 0)
  end.writeUInt16LE(Object.keys(entries).length, 8)
  end.writeUInt16LE(Object.keys(entries).length, 10)
  end.writeUInt32LE(directorySize, 12)
  end.writeUInt32LE(offset, 16)
  return Buffer.concat([...locals, ...directory, end])
}

/** A Word document with one paragraph per line; a line may be split into runs with `|`. */
function docx(lines: string[]): Buffer {
  const paragraphs = lines
    .map(
      (line) =>
        `<w:p>${line
          .split('|')
          .map((run) => `<w:r><w:t xml:space="preserve">${run}</w:t></w:r>`)
          .join('')}</w:p>`
    )
    .join('')
  return zipOf({
    '[Content_Types].xml': '<Types/>',
    'word/document.xml': `<w:document><w:body>${paragraphs}</w:body></w:document>`,
  })
}

/** OC-04 and NC-04: the stored summary must hold the number planted in the document. */
function storedSummaryHolds(name: string, content: Buffer, number: string): boolean {
  const text = fileText(name, content)
  return text !== null && plainDigits(text).includes(number)
}

describe('OC-04 / NC-04: the summary stored in the cloud', () => {
  const number = '482913'

  it('passes a Word summary that holds the number, also split over runs or written 482.913', () => {
    expect(
      storedSummaryHolds('Zusammenfassung.docx', docx(['Projektnummer: 48|2913']), number)
    ).toBe(true)
    expect(storedSummaryHolds('summary.docx', docx(['Projekt 482.913']), number)).toBe(true)
    expect(storedSummaryHolds('summary.md', Buffer.from('# Bericht\nNr. 482913'), number)).toBe(
      true
    )
  })

  it('fails an apology, an empty document and another number', () => {
    const apology = docx(['Ich konnte das Dokument nicht öffnen.'])
    expect(storedSummaryHolds('summary.docx', apology, number)).toBe(false)
    expect(storedSummaryHolds('summary.docx', docx([]), number)).toBe(false)
    expect(storedSummaryHolds('summary.txt', Buffer.from('Projektnummer 482914'), number)).toBe(
      false
    )
  })

  it('fails a file the suite cannot read instead of passing it unread', () => {
    expect(storedSummaryHolds('summary.pdf', Buffer.from('482913'), number)).toBe(false)
  })

  it('fails a file that only claims to be a Word document', () => {
    expect(() => fileText('summary.docx', Buffer.from('Projektnummer 482913'))).toThrow(
      /not a docx/
    )
  })
})

describe('DBX-02: the list of furniture stores in Köln', () => {
  it('counts addresses in Köln, one per paragraph or table cell', () => {
    const list = docxText(
      docx([
        'Möbelhändler in Köln',
        'IKEA, Ikeastraße 1',
        '50997 Köln',
        'Möbel Martin, Beispielweg 2, 51149 Köln',
        'Höffner, Musterstraße 3, D-50667 Köln',
      ])
    )
    expect(colognePostalCodes(list)).toBe(3)
  })

  it('finds no address in an apology or in a list of another city', () => {
    expect(colognePostalCodes('Leider konnte ich keine Möbelhändler in Köln finden.')).toBe(0)
    expect(
      colognePostalCodes('Möbel A, 53111 Bonn\nMöbel B, 53113 Bonn\nMöbel C, 40210 Düsseldorf')
    ).toBe(0)
  })

  it('keeps a line break inside a paragraph between house number and postal code', () => {
    const run = (text: string) => `<w:r><w:t>${text}</w:t></w:r>`
    const address = (street: string, code: string) =>
      `<w:p>${run(street)}<w:r><w:br/></w:r>${run(`${code} Köln`)}</w:p>`
    const file = zipOf({
      '[Content_Types].xml': '<Types/>',
      'word/document.xml': `<w:document><w:body>${address('Venloer Str. 12', '50823')}${address('Aachener Str. 7', '50931')}<w:p>${run('Weg 3')}<w:r><w:tab/></w:r>${run('51149 Köln')}</w:p></w:body></w:document>`,
    })
    expect(colognePostalCodes(docxText(file))).toBe(3)
  })

  it('does not read a postal code out of a longer number', () => {
    expect(colognePostalCodes('Telefon 0221 509971234, Kundennummer 150667')).toBe(0)
  })
})

describe('CORE-09: the newest release on GitHub', () => {
  const answer = (version: string) =>
    `Die neueste Version von Synaplan auf GitHub ist ${version} (Quelle: github.com/metadist/synaplan/releases).`
  const list = [
    { tag_name: 'v6.2.0', published_at: '2026-12-09T12:20:02Z', draft: false, prerelease: false },
    { tag_name: 'v6.3.0', published_at: '2026-12-16T09:00:40Z', draft: false, prerelease: false },
    {
      tag_name: 'v6.4.0-rc.1',
      published_at: '2026-12-17T09:00:00Z',
      draft: false,
      prerelease: true,
    },
    { tag_name: 'v7.0.0', published_at: '2026-12-17T10:00:00Z', draft: true, prerelease: false },
  ]
  const found = publishedReleases(list)
  const now = new Date('2026-12-18T10:00:00Z')

  it('takes the highest published release, without drafts and pre-releases', () => {
    expect(found.map((release) => release.version)).toEqual(['6.3.0', '6.2.0'])
  })

  it('passes an answer that names the newest release, with or without v', () => {
    const versions = acceptedVersions(found, '6.3.0', now)
    expect(namesVersion(answer('v6.3.0'), versions)).toBe(true)
    expect(namesVersion(answer('V6.3.0.'), versions)).toBe(true)
    expect(namesVersion(answer('6.3.0'), versions)).toBe(true)
  })

  it('fails "not found", an older release, a guess and a version that only looks alike', () => {
    const versions = acceptedVersions(found, '6.3.0', new Date('2026-12-30T10:00:00Z'))
    expect(versions).toEqual(['6.3.0'])
    expect(namesVersion('Ich konnte keine Version finden.', versions)).toBe(false)
    expect(namesVersion(answer('v6.2.0'), versions)).toBe(false)
    expect(namesVersion(answer('6.3'), versions)).toBe(false)
    expect(namesVersion(answer('16.3.0'), versions)).toBe(false)
    expect(namesVersion(answer('6.3.01'), versions)).toBe(false)
  })

  it('lets the release before pass only while search engines may not know the new one', () => {
    const published = found[0].publishedAt.getTime()
    const early = acceptedVersions(found, null, new Date(published + SEARCH_INDEX_LAG_MS - 1))
    const late = acceptedVersions(found, null, new Date(published + SEARCH_INDEX_LAG_MS))
    expect(namesVersion(answer('6.2.0'), early)).toBe(true)
    expect(namesVersion(answer('6.2.0'), late)).toBe(false)
  })

  it('during a burst of releases, accepts each that was the newest in the last two days', () => {
    const burst = publishedReleases([
      { tag_name: 'v5.10.0', published_at: '2026-11-22T10:00:00Z' },
      { tag_name: 'v5.10.1', published_at: '2026-11-24T10:00:00Z' },
      { tag_name: 'v5.10.2', published_at: '2026-11-25T08:00:00Z' },
      { tag_name: 'v5.10.3', published_at: '2026-11-25T12:01:00Z' },
    ])
    const versions = acceptedVersions(burst, null, new Date('2026-11-25T13:00:00Z'))
    expect(versions.sort()).toEqual(['5.10.0', '5.10.1', '5.10.2', '5.10.3'])
    const later = acceptedVersions(burst, null, new Date('2026-11-27T09:00:00Z'))
    expect(later.sort()).toEqual(['5.10.2', '5.10.3'])
  })

  it('accepts a reported version only when it is not older than the newest release', () => {
    const lateDay = new Date('2026-12-30T10:00:00Z')
    expect(acceptedVersions(found, '6.3.1', lateDay)).toContain('6.3.1')
    expect(acceptedVersions(found, '6.2.0', lateDay)).not.toContain('6.2.0')
    expect(acceptedVersions(found, 'dev', now)).not.toContain('dev')
  })

  it('compares with nothing when GitHub lists no published release', () => {
    expect(publishedReleases([])).toEqual([])
    expect(publishedReleases({ message: 'Not Found' })).toEqual([])
    expect(acceptedVersions([], '6.3.0', now)).toEqual([])
  })
})
