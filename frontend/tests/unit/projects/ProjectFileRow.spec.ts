import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import ProjectFileRow from '@/components/projects/ProjectFileRow.vue'
import type { ProjectSourceItem } from '@/services/api/projectsApi'
import de from '@/i18n/locales/de/files.json'
import en from '@/i18n/locales/en/files.json'
import es from '@/i18n/locales/es/files.json'
import fr from '@/i18n/locales/fr/files.json'
import tr from '@/i18n/locales/tr/files.json'
import { englishI18n, projectFile } from './fixtures'

vi.mock('@/services/api/httpClient', () => ({
  getApiBaseUrl: () => 'https://api.example.test',
}))

vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ userLevel: 'NEW' }) }))
vi.mock('@/stores/config', () => ({ useConfigStore: () => ({ billing: { enabled: true } }) }))
vi.mock('@/composables/usePartnerPlan', () => ({ canBuyPlan: () => true }))

vi.mock('@/services/api/mediaAuth', () => ({
  useMediaSrc: () => ({ mediaSrc: (url: string) => url }),
}))

function mountRow(file: ProjectSourceItem, props: Record<string, unknown> = {}) {
  return mount(ProjectFileRow, {
    props: { file, ...props },
    global: { plugins: [englishI18n()], stubs: { Icon: true } },
  })
}

const find = (wrapper: ReturnType<typeof mountRow>, id: string) =>
  wrapper.find(`[data-testid="${id}"]`)

describe('ProjectFileRow', () => {
  it('shows what the AI read from a ready file', () => {
    const wrapper = mountRow(projectFile({ summary: 'An offer for a kitchen, 12,400 EUR.' }))
    expect(wrapper.attributes('data-state')).toBe('ready')
    expect(find(wrapper, 'text-project-file-summary').text()).toBe(
      'Read: An offer for a kitchen, 12,400 EUR.'
    )
    expect(find(wrapper, 'btn-project-file-read').exists()).toBe(false)
    expect(find(wrapper, 'btn-project-file-retry').exists()).toBe(false)
  })

  it('shows "Reading…" while a file is read, with nothing to press', () => {
    const wrapper = mountRow(projectFile({ state: 'reading' }))
    expect(find(wrapper, 'text-project-file-reading').text()).toContain('Reading…')
    expect(find(wrapper, 'btn-project-file-retry').exists()).toBe(false)
  })

  it('shows "Not read yet" with "Read now"', async () => {
    const wrapper = mountRow(projectFile({ state: 'unread' }))
    expect(find(wrapper, 'text-project-file-unread').text()).toContain('Not read yet')
    const button = find(wrapper, 'btn-project-file-read')
    expect(button.text()).toBe('Read now')
    await button.trigger('click')
    expect(wrapper.emitted('read')).toEqual([[7]])
  })

  it('shows "Reading…" for a file that is read again', () => {
    const wrapper = mountRow(projectFile({ state: 'unread' }), { busy: true })
    expect(wrapper.attributes('data-state')).toBe('reading')
    expect(find(wrapper, 'btn-project-file-read').exists()).toBe(false)
  })

  it('shows why a file failed and offers "Try again"', async () => {
    const wrapper = mountRow(projectFile({ state: 'failed', reason: 'cURL error 28' }))
    const failed = find(wrapper, 'text-project-file-failed')
    expect(failed.text()).toContain('Could not be read')
    expect(failed.text()).toContain(en.files.failure.unknown)
    expect(failed.text()).not.toContain('cURL')
    await find(wrapper, 'btn-project-file-retry').trigger('click')
    expect(wrapper.emitted('read')).toEqual([[7]])
  })

  it('offers "Try again" for pasted text that could not be indexed, not for a file that is gone', () => {
    const retry = (row: Partial<ProjectSourceItem>) =>
      find(mountRow(projectFile({ state: 'failed', ...row })), 'btn-project-file-retry').exists()
    expect(retry({ kind: 'text', failure: 'not_saved' })).toBe(true)
    expect(retry({ failure: 'file_missing' })).toBe(false)
  })

  it('says in the page language why an encrypted mail could not be read, with nothing to retry', () => {
    const wrapper = mountRow(
      projectFile({ name: 'sealed.eml', state: 'failed', failure: 'mail_encrypted' })
    )
    expect(find(wrapper, 'text-project-file-failed').text()).toContain('encrypted')
    expect(find(wrapper, 'btn-project-file-retry').exists()).toBe(false)
  })

  it('names the parts a mail left out, with the reason', () => {
    const wrapper = mountRow(
      projectFile({
        name: 'scan.eml',
        attachments: 25,
        mail: {
          from: 'scan@example.org',
          date: null,
          subject: 'Receipts',
          leftOut: [
            { name: 'invoice.pdf.exe', reason: 'type_refused', count: 1 },
            { name: 'receipt-26.txt', reason: 'too_many', count: 1 },
            { name: 'receipt-27.txt', reason: 'too_many', count: 1 },
            { name: 'receipt-28.txt', reason: 'too_many', count: 3 },
            { name: 'a.mov', reason: 'too_large', count: 1 },
            { name: 'b.mov', reason: 'too_large', count: 1 },
            { name: 'c.mov', reason: 'too_large', count: 1 },
          ],
        },
      })
    )
    expect(find(wrapper, 'text-project-file-left-out').text()).toBe(
      'Not taken: invoice.pdf.exe (file type not allowed); ' +
        'receipt-26.txt, receipt-27.txt and 3 more (more attachments than one mail may bring); ' +
        'a.mov, b.mov and one more (too large)'
    )
  })

  it('prefers the sentence of the failure code to the raw words of the reader', () => {
    const wrapper = mountRow(
      projectFile({ state: 'failed', failure: 'no_text', reason: 'raw reader words' })
    )
    const text = find(wrapper, 'text-project-file-failed').text()
    expect(text).toContain('No text could be read')
    expect(text).not.toContain('raw reader words')
  })

  it.each([
    'page_login',
    'page_refused',
    'page_unsupported',
    'page_no_text',
    'page_unreachable',
    'not_saved',
  ])('says why a link could not be read in every language: %s', (failure) => {
    for (const { files } of [en, de, es, fr, tr]) {
      const sentence = (files.failure as Record<string, string>)[failure]
      // What happened, and what to do now.
      expect(sentence).toMatch(/^\p{Lu}[^{]+\. \p{Lu}[^{]+\.$/u)
      expect(sentence).not.toMatch(/HTTP|\d/)
    }
    const wrapper = mountRow(
      projectFile({ kind: 'link', state: 'failed', failure, reason: 'HTTP 403' })
    )
    const text = find(wrapper, 'text-project-file-failed').text()
    expect(text).toContain((en.files.failure as Record<string, string>)[failure])
    expect(text).not.toContain('HTTP 403')
    expect(find(wrapper, 'btn-project-file-retry').exists()).toBe(true)
  })

  it('says a full storage in the words the upload uses', () => {
    const wrapper = mountRow(
      projectFile({ kind: 'link', state: 'failed', failure: 'storage_full', reason: 'raw words' })
    )
    const text = find(wrapper, 'text-project-file-failed').text()
    expect(text).toContain(en.files.refusal.storage.plan)
    expect(text).not.toContain('raw words')
  })

  it.each([
    ['unreadable', 'This calendar file could not be read'],
    ['tooMany', 'This calendar file has too many dates'],
    [
      'full',
      'This project is full. Remove entries you no longer need, then the file is read again.',
    ],
  ] as const)('says why a calendar file brought no dates: %s', (calendar, sentence) => {
    const wrapper = mountRow(projectFile({ name: 'dates.ics', calendar }))
    expect(find(wrapper, 'text-project-file-left-out').text()).toBe(sentence)
  })

  it('says that a calendar file is older than the date', () => {
    const wrapper = mountRow(
      projectFile({ name: 'dates.ics', calendar: 'nothing', calendarOlder: true })
    )
    expect(find(wrapper, 'text-project-file-left-out').text()).toBe(
      'Read. This file is older than the date in the project and was left out.'
    )
  })

  it.each(['read', 'nothing'] as const)(
    'says nothing of a calendar file that was %s',
    (calendar) => {
      const wrapper = mountRow(projectFile({ name: 'dates.ics', calendar }))
      expect(find(wrapper, 'text-project-file-left-out').exists()).toBe(false)
    }
  )

  it('says nothing about left-out parts when a mail brought everything', () => {
    const wrapper = mountRow(
      projectFile({ mail: { from: 'a@example.org', date: null, subject: 'Hi', leftOut: [] } })
    )
    expect(find(wrapper, 'text-project-file-left-out').exists()).toBe(false)
  })

  it('names a mail by its sender and subject and counts its attachments', () => {
    const wrapper = mountRow(
      projectFile({
        name: 'mail.eml',
        origin: 'upload',
        attachments: 2,
        mail: {
          from: '"Dr. Weiss" <weiss@example.org>',
          date: null,
          subject: 'Your results',
          leftOut: [],
        },
      })
    )
    expect(find(wrapper, 'btn-project-file-open').text()).toBe('Dr. Weiss: Your results')
    expect(find(wrapper, 'text-project-file-meta').text()).toContain('2 attachments')
  })

  it('says which mail an attachment came from', () => {
    const wrapper = mountRow(projectFile({ origin: 'mail', parentId: 3 }), {
      mailFrom: 'Dr. Weiss <weiss@example.org>',
    })
    expect(find(wrapper, 'text-project-file-meta').text()).toContain('from the mail of Dr. Weiss')
  })

  it('says when a file was made in the chat', () => {
    const wrapper = mountRow(projectFile({ origin: 'made' }))
    expect(find(wrapper, 'text-project-file-meta').text()).toContain('made in the chat')
  })

  it('links a web address only, never another scheme', () => {
    const web = mountRow(projectFile({ kind: 'link', sourceUrl: 'https://example.org/a' }))
    expect(find(web, 'link-project-file-url').attributes('href')).toBe('https://example.org/a')
    expect(find(web, 'link-project-file-url').attributes('rel')).toBe('noopener noreferrer')

    const script = mountRow(projectFile({ kind: 'link', sourceUrl: 'javascript:alert(1)' }))
    expect(find(script, 'link-project-file-url').exists()).toBe(false)
  })

  it('shows a photo by its small picture', () => {
    const wrapper = mountRow(projectFile({ name: 'a.jpg', thumbUrl: '/api/v1/files/7/thumb' }))
    expect(find(wrapper, 'img-project-file-thumb').attributes('src')).toBe(
      'https://api.example.test/api/v1/files/7/thumb'
    )
  })

  it('offers open, download, move and delete in the house order', async () => {
    const wrapper = mountRow(projectFile())
    const ids = wrapper
      .findAll('[data-testid^="btn-project-file-"]')
      .map((button) => button.attributes('data-testid'))
    expect(ids).toEqual([
      'btn-project-file-open',
      'btn-project-file-preview',
      'btn-project-file-download',
      'btn-project-file-move',
      'btn-project-file-remove',
    ])

    await find(wrapper, 'btn-project-file-move').trigger('click')
    const [id, button] = wrapper.emitted('move')![0]
    expect(id).toBe(7)
    expect(button).toBe(find(wrapper, 'btn-project-file-move').element)

    await find(wrapper, 'input-project-file-select').setValue(true)
    expect(wrapper.emitted('toggle')).toEqual([[7]])
  })

  const UPLOADED_JAN_15 = Date.UTC(2026, 0, 15, 12) / 1000
  const SENT = { from: 'Dr. Weiss <weiss@example.org>', date: '2026-12-08 10:00 UTC' }

  it('dates a mail by the day it was sent, not the day it arrived', () => {
    const wrapper = mountRow(
      projectFile({
        createdAt: UPLOADED_JAN_15,
        mail: { ...SENT, subject: 'Your results', leftOut: [] },
      })
    )
    const meta = find(wrapper, 'text-project-file-meta').text()
    expect(meta).toContain('Dec 8')
    expect(meta).not.toContain('Jan 15')
  })

  it('dates an attachment by its mail', () => {
    const wrapper = mountRow(
      projectFile({ origin: 'mail', parentId: 3, createdAt: UPLOADED_JAN_15 }),
      { mailFrom: SENT.from, mailDate: SENT.date }
    )
    expect(find(wrapper, 'text-project-file-meta').text()).toContain('Dec 8')
  })

  it('keeps the upload day when the mail names no date it can read', () => {
    const wrapper = mountRow(
      projectFile({
        createdAt: UPLOADED_JAN_15,
        mail: { from: SENT.from, date: null, subject: 'Your results', leftOut: [] },
      })
    )
    expect(find(wrapper, 'text-project-file-meta').text()).toContain('Jan 15')
  })

  it('gives a file without a picture the room of one, so the names line up', () => {
    const plain = mountRow(projectFile())
    expect(find(plain, 'icon-project-file-kind').classes()).toEqual(
      expect.arrayContaining(['h-9', 'w-9'])
    )
    const photo = mountRow(projectFile({ name: 'a.jpg', thumbUrl: '/api/v1/files/7/thumb' }))
    expect(find(photo, 'img-project-file-thumb').classes()).toEqual(
      expect.arrayContaining(['h-9', 'w-9'])
    )
  })
})
