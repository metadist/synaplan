import { describe, expect, it } from 'vitest'
import {
  UPLOAD_BATCH,
  chunk,
  cleanGroupName,
  commonGroup,
  groupFiles,
  groupNames,
  leftOutByReason,
  mailSender,
  mailSentAt,
  previewKindOf,
} from '@/utils/projectFiles'
import { projectFile } from './fixtures'

describe('projectFiles helpers', () => {
  it('cuts a drop of 150 photos into requests of 20', () => {
    const parts = chunk(
      Array.from({ length: 150 }, (_, i) => i),
      UPLOAD_BATCH
    )
    expect(parts).toHaveLength(8)
    expect(parts.slice(0, 7).every((part) => part.length === 20)).toBe(true)
    expect(parts[7]).toHaveLength(10)
  })

  it('opens a web page and an SVG as a page, never as an image', () => {
    expect(previewKindOf(projectFile({ name: 'Landing.html' }))).toBe('page')
    expect(previewKindOf(projectFile({ name: 'logo.SVG' }))).toBe('page')
    expect(previewKindOf(projectFile({ name: 'photo.jpg' }))).toBe('image')
  })

  it('tells a mail, a document, a film, a sound and plain text apart', () => {
    const mail = { from: 'a@example.org', date: null, subject: 'Hi', leftOut: [] }
    expect(previewKindOf(projectFile({ name: 'x.eml' }))).toBe('mail')
    expect(previewKindOf(projectFile({ name: 'note', mail }))).toBe('mail')
    expect(previewKindOf(projectFile({ name: 'Offer.docx' }))).toBe('pdf')
    expect(previewKindOf(projectFile({ name: 'clip.mp4' }))).toBe('video')
    expect(previewKindOf(projectFile({ name: 'memo.m4a' }))).toBe('audio')
    expect(previewKindOf(projectFile({ name: 'Notes', kind: 'text' }))).toBe('text')
    expect(previewKindOf(projectFile({ name: 'https://example.org/a.pdf', kind: 'link' }))).toBe(
      'text'
    )
  })

  it('names a mail sender without the address', () => {
    expect(mailSender('"Dr. Weiss" <weiss@example.org>')).toBe('Dr. Weiss')
    expect(mailSender('Anna Roth <anna@example.org>')).toBe('Anna Roth')
    expect(mailSender('anna@example.org')).toBe('anna@example.org')
    expect(mailSender('<anna@example.org>')).toBe('anna@example.org')
    expect(mailSender(null)).toBe('')
    expect(mailSender('"" <anna@example.org>')).toBe('anna@example.org')
    // A header as long as its sender likes is still read at once.
    expect(mailSender(' '.repeat(200_000) + 'x')).toBe('x')
  })

  it('keeps a group name to one clean line of 64 characters', () => {
    expect(cleanGroupName('  Bank \n 2026\t ')).toBe('Bank 2026')
    expect(cleanGroupName('a\u0000b\u007f')).toBe('ab')
    expect(cleanGroupName('x'.repeat(80))).toHaveLength(64)
    expect(cleanGroupName('   ')).toBe('')
  })

  it('puts named groups in order and "Other" last', () => {
    const files = [
      projectFile({ id: 1, group: null }),
      projectFile({ id: 2, group: 'Tax' }),
      projectFile({ id: 3, group: 'bank' }),
      projectFile({ id: 4, group: 'Tax' }),
    ]
    expect(groupNames(files, 'en')).toEqual(['bank', 'Tax'])
    const groups = groupFiles(files, '', 'en')
    expect(groups.map((g) => g.name)).toEqual(['bank', 'Tax', null])
    expect(groups[1].files.map((f) => f.id)).toEqual([2, 4])
  })

  it('searches the name, what was read, the group and the mail', () => {
    const files = [
      projectFile({ id: 1, name: 'Offer.pdf', summary: 'An offer for a kitchen' }),
      projectFile({ id: 2, name: 'scan.pdf', group: 'Kitchen plans' }),
      projectFile({
        id: 3,
        name: 'mail.eml',
        mail: { from: 'kitchen@example.org', date: null, subject: 'Dates', leftOut: [] },
      }),
      projectFile({ id: 4, name: 'Car.pdf' }),
    ]
    const found = groupFiles(files, ' KITCHEN ', 'en').flatMap((g) => g.files.map((f) => f.id))
    expect(found.sort()).toEqual([1, 2, 3])
    expect(groupFiles(files, 'nothing', 'en')).toEqual([])
  })

  it('names the group most files of an upload went to', () => {
    expect(commonGroup([projectFile(), projectFile()])).toBeNull()
    expect(
      commonGroup([
        projectFile({ group: 'Tax' }),
        projectFile({ group: 'Bank' }),
        projectFile({ group: 'Bank' }),
      ])
    ).toBe('Bank')
  })
})

describe('mailSentAt', () => {
  it('reads the date the server writes into a mail head', () => {
    expect(mailSentAt('2026-12-08 10:05 UTC')?.toISOString()).toBe('2026-12-08T10:05:00.000Z')
  })

  it('answers null for anything else, so the row keeps its own date', () => {
    for (const value of [
      null,
      undefined,
      '',
      '2026-12-08 10:05',
      'Mon, 8 Dec 2026 10:05:00 +0000',
      '2026-02-30 10:00 UTC',
      '2026-12-08 24:00 UTC',
    ]) {
      expect(mailSentAt(value)).toBeNull()
    }
  })
})

describe('leftOutByReason', () => {
  it('keeps the first names and counts every part, one entry per reason', () => {
    expect(
      leftOutByReason([
        { name: 'a.exe', reason: 'type_refused', count: 1 },
        { name: 'r26.txt', reason: 'too_many', count: 1 },
        { name: 'r27.txt', reason: 'too_many', count: 2 },
        { name: 'b.exe', reason: 'type_refused', count: 1 },
        { name: 'r28.txt', reason: 'too_many', count: 1 },
        { name: 'huge.mov', reason: 'too_large', count: 1 },
      ])
    ).toEqual([
      { reason: 'type_refused', names: ['a.exe', 'b.exe'], count: 2 },
      { reason: 'too_many', names: ['r26.txt', 'r27.txt'], count: 4 },
      { reason: 'too_large', names: ['huge.mov'], count: 1 },
    ])
  })

  it('counts a repeated name as several parts', () => {
    expect(leftOutByReason([{ name: 'logo.exe', reason: 'type_refused', count: 3 }])).toEqual([
      { reason: 'type_refused', names: ['logo.exe'], count: 3 },
    ])
  })
})
