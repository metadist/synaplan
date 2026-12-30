import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { isAboutLimit, useUploadRefusal, type RefusedFile } from '@/composables/useFileRefusal'
import { ApiError } from '@/services/api/httpClient'
import { UploadFailedError } from '@/services/filesService'
import de from '@/i18n/locales/de/files.json'
import en from '@/i18n/locales/en/files.json'
import es from '@/i18n/locales/es/files.json'
import fr from '@/i18n/locales/fr/files.json'
import tr from '@/i18n/locales/tr/files.json'
import { RESET_AT } from '../projects/fixtures'

/** What the account can do about a used-up limit. */
const plan = vi.hoisted(() => ({ billing: true, canBuy: true, level: 'NEW' }))

vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ userLevel: plan.level }) }))
vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({ billing: { enabled: plan.billing } }),
}))
vi.mock('@/composables/usePartnerPlan', () => ({ canBuyPlan: () => plan.canBuy }))

const error = vi.fn()
vi.mock('@/composables/useNotification', () => ({ useNotification: () => ({ error }) }))

/** How long a sentence about the limit or the storage stays. */
const LIMIT_TOAST_MS = 10000

const messages = { de, en, es, fr, tr }
type Locale = keyof typeof messages

const OTHERWISE = 'files.describeSortFailed'
const FILE: RefusedFile = { filename: 'plan.pdf', code: 'rate_limited' }
const STORAGE = new ApiError(409, 'A sentence of the server', 'storage_full')

type UploadRefusal = ReturnType<typeof useUploadRefusal>

function refusalIn(locale: Locale): UploadRefusal & { ofFile: (file: RefusedFile) => string } {
  let refusal!: UploadRefusal
  const Host = defineComponent({
    setup() {
      refusal = useUploadRefusal()
      return () => h('div')
    },
  })
  const i18n = createI18n({ legacy: false, locale, messages })
  mount(Host, { global: { plugins: [i18n] } }).unmount()
  return {
    ...refusal,
    ofFile(file) {
      error.mockClear()
      refusal.sayFiles([file])
      expect(error).toHaveBeenCalledTimes(1)
      return error.mock.calls[0][0]
    },
  }
}

function refused(code?: string, details?: Record<string, unknown>): ApiError {
  return new ApiError(429, 'A sentence of the server', code, details)
}

/** A point in time as the page writes it, in the time zone the test runs in. */
function written(locale: Locale, unixSeconds: number): string {
  return new Date(unixSeconds * 1000).toLocaleString(locale, {
    dateStyle: 'medium',
    timeStyle: 'short',
  })
}

describe('useFileRefusal', () => {
  beforeEach(() => {
    error.mockClear()
    Object.assign(plan, { billing: true, canBuy: true, level: 'NEW' })
  })

  it.each<[Locale, string, string, string]>([
    ['de', '15.01.2027', 'größeren Plan', 'Nutzungsguthaben'],
    ['en', 'Jan 15, 2027', 'larger plan', 'usage budget'],
    ['es', '15 ene 2027', 'plan más grande', 'presupuesto de uso'],
    ['fr', '15 janv. 2027', 'offre plus grande', 'budget d’utilisation'],
    ['tr', '15 Oca 2027', 'büyük bir plana', 'Kullanım bütçen'],
  ])('tells the three reasons apart in %s', (locale, day, larger, budget) => {
    const { ofRequest, ofFile } = refusalIn(locale)
    const forGood = [ofRequest(refused('rate_limited'), OTHERWISE), ofFile(FILE)]
    const forNow = [
      ofRequest(refused('rate_limited', { resetAt: RESET_AT }), OTHERWISE),
      ofFile({ ...FILE, resetAt: RESET_AT }),
    ]

    for (const sentence of forGood) {
      expect(sentence).toContain(larger)
      expect(sentence).not.toContain('2027')
    }
    for (const sentence of forNow) {
      expect(sentence).toContain(day)
      expect(sentence).not.toContain(larger)
    }
    expect(forGood[1]).toContain('plan.pdf')
    expect(forNow[1]).toContain('plan.pdf')
    expect(ofRequest(refused('budget_used_up'), OTHERWISE)).toContain(budget)
  })

  it.each<[string, Partial<typeof plan>, string]>([
    ['a larger plan is for sale', {}, ' Move to a larger plan to have more files read.'],
    [
      'the server sells no plan',
      { billing: false },
      ' Ask the person who runs this Synaplan for more.',
    ],
    // A server that sells no plan has none to move to, whatever the app could buy.
    [
      'the server sells no plan and the account is on the largest',
      { billing: false, level: 'BUSINESS' },
      ' Ask the person who runs this Synaplan for more.',
    ],
    ['a partner sets the plan, or the app cannot buy here', { canBuy: false }, ''],
    ['the account is on the largest plan', { level: 'BUSINESS' }, ''],
  ])('names a step only where there is one: %s', (_case, account, step) => {
    Object.assign(plan, account)
    const { ofRequest, ofFile } = refusalIn('en')

    expect(ofRequest(refused('rate_limited'), OTHERWISE)).toBe(
      `Your limit for reading files is used up.${step}`
    )
    expect(ofFile(FILE)).toBe(`plan.pdf: your limit for reading files is used up.${step}`)
  })

  it.each<[Locale, string, string]>([
    ['de', 'Frag die Person, die dieses Synaplan betreibt', 'aufgebraucht.'],
    ['en', 'Ask the person who runs this Synaplan', 'used up.'],
    ['es', 'Pide más a la persona que administra este Synaplan', 'archivos.'],
    ['fr', 'Demandez à la personne qui gère ce Synaplan', 'atteinte.'],
    ['tr', 'Synaplan’ı yöneten kişiye', 'doldu.'],
  ])('has the sentences without a plan to buy in %s', (locale, ask, end) => {
    plan.billing = false
    const asked = refusalIn(locale)
    expect(asked.ofRequest(refused('rate_limited'), OTHERWISE)).toContain(ask)
    expect(asked.ofFile(FILE)).toContain(ask)

    Object.assign(plan, { billing: true, canBuy: false })
    const plain = refusalIn(locale)
    for (const sentence of [
      plain.ofRequest(refused('rate_limited'), OTHERWISE),
      plain.ofFile(FILE),
    ]) {
      expect(sentence.endsWith(end)).toBe(true)
      expect(sentence).not.toMatch(/files\.refusal/)
    }
  })

  it.each<[string, Partial<typeof plan>, string]>([
    ['a larger plan is for sale', {}, 'Delete files or move to a larger plan for more space.'],
    [
      'the server sells no plan',
      { billing: false },
      'Delete files or ask the person who runs this Synaplan for more.',
    ],
    ['a partner sets the plan', { canBuy: false }, 'Delete files to make room.'],
    ['the largest plan', { level: 'BUSINESS' }, 'Delete files to make room.'],
  ])(
    'names a larger plan for a full storage only where one can be bought: %s',
    (_c, account, step) => {
      Object.assign(plan, account)
      const { ofRequest, ofFile, ofStored, storageFull } = refusalIn('en')
      const sentence = `Your storage is full. ${step}`

      expect(ofRequest(STORAGE, OTHERWISE)).toBe(sentence)
      expect(ofStored('storage_full')).toBe(sentence)
      expect(storageFull()).toBe(sentence)
      expect(ofFile({ filename: 'plan.pdf', code: 'storage_full' })).toBe(
        `plan.pdf: your storage is full. ${step}`
      )
    }
  )

  it.each<[Locale, string, string, string]>([
    ['de', 'größeren Plan', 'Frag die Person, die dieses Synaplan betreibt', 'Platz'],
    ['en', 'larger plan', 'ask the person who runs this Synaplan', 'room'],
    ['es', 'plan más grande', 'a la persona que administra este Synaplan', 'espacio'],
    ['fr', 'offre plus grande', 'à la personne qui gère ce Synaplan', 'place'],
    ['tr', 'büyük bir plana', 'Synaplan’ı yöneten kişiye', 'Yer'],
  ])('has the three sentences for a full storage in %s', (locale, larger, ask, room) => {
    expect(refusalIn(locale).storageFull()).toContain(larger)
    plan.billing = false
    expect(refusalIn(locale).storageFull().toLowerCase()).toContain(ask.toLowerCase())
    Object.assign(plan, { billing: true, canBuy: false })
    const only = refusalIn(locale).storageFull()
    expect(only).toContain(room)
    expect(only).not.toContain(larger)
    expect(only).not.toContain('Synaplan')
  })

  it('says files refused for the same reason in one sentence', () => {
    const { sayFiles } = refusalIn('en')
    const over = (filename: string): RefusedFile => ({ filename, code: 'rate_limited' })
    sayFiles([
      over('a.pdf'),
      { filename: 'b.zip', code: 'type_refused' },
      over('c.pdf'),
      over('d.pdf'),
      over('e.pdf'),
      over('f.pdf'),
      { filename: 'g.pdf', code: 'empty' },
      { filename: 'h.pdf', code: 'empty' },
    ])

    expect(error.mock.calls).toEqual([
      [
        'a.pdf, c.pdf, d.pdf and 2 more: your limit for reading files is used up. Move to a larger plan to have more files read.',
        LIMIT_TOAST_MS,
      ],
      ['b.zip: this kind of file cannot be added.'],
      ['g.pdf, h.pdf: these files are empty. If they sit in a cloud folder, download them first.'],
    ])
  })

  it('puts files without a reason it knows into one sentence, and says nothing for none', () => {
    const { sayFiles } = refusalIn('en')
    sayFiles([])
    expect(error).not.toHaveBeenCalled()

    sayFiles([{ filename: 'a.bin' }, { filename: 'b.bin', code: 'a_newer_reason' }])
    expect(error.mock.calls).toEqual([['a.bin, b.bin: these files could not be added.']])
  })

  it('says how large a file may be where the server said it', () => {
    const { ofFile } = refusalIn('en')
    const file = { filename: 'film.mov', code: 'too_large' }
    expect(ofFile(file)).toBe('film.mov: the file is too large.')
    expect(ofFile({ ...file, maxSize: 128 * 1024 * 1024 })).toBe(
      'film.mov: the file is too large. One file can have up to 128.0 MB.'
    )
  })

  it.each(Object.keys(messages) as Locale[])(
    'has every sentence for one and for two in %s',
    (l) => {
      const { sayFiles } = refusalIn(l)
      for (const code of ['type_refused', 'too_large', 'empty', 'failed']) {
        for (const names of [['a.pdf'], ['a.pdf', 'b.pdf']]) {
          error.mockClear()
          sayFiles(names.map((filename) => ({ filename, code })))
          const sentence: string = error.mock.calls[0][0]
          expect(sentence).toContain(names.join(', '))
          expect(sentence).not.toMatch(/files\.refusal|[{|}]/)
        }
      }
    }
  )

  it('keeps a sentence about the limit longer than a short one', () => {
    const { sayRequest } = refusalIn('en')
    sayRequest(refused('rate_limited'), OTHERWISE)
    sayRequest(STORAGE, OTHERWISE)
    sayRequest(new ApiError(500, 'A sentence of the server'), OTHERWISE)
    expect(error.mock.calls).toEqual([
      [expect.stringContaining('limit for reading files'), LIMIT_TOAST_MS],
      [expect.stringContaining('storage is full'), LIMIT_TOAST_MS],
      [en.files.describeSortFailed],
    ])
  })

  it('says a stored reason only when it knows it', () => {
    const { ofStored } = refusalIn('en')
    expect(ofStored('no_text')).toBe(en.files.failure.no_text)
    expect(ofStored('a_newer_reason')).toBeNull()
    expect(ofStored(null)).toBeNull()
    expect(ofStored(undefined)).toBeNull()
  })

  it('says why a stored file could not be read, and never the words of the server', () => {
    const { ofRequest, sayUnread } = refusalIn('de')
    const { failure, refusal } = de.files
    const answer = (status: number, code?: string) => new ApiError(status, 'cURL error 28', code)

    expect(ofRequest(answer(500, 'interrupted'), OTHERWISE)).toBe(failure.interrupted)
    expect(ofRequest(answer(422, 'no_text'), OTHERWISE)).toBe(failure.no_text)
    expect(ofRequest(answer(409, 'already_reading'), OTHERWISE)).toBe(refusal.reading)
    expect(ofRequest(answer(500), OTHERWISE)).toBe(de.files.describeSortFailed)

    error.mockClear()
    sayUnread([
      { filename: 'ok.txt', status: 'vectorized' },
      { filename: 'waits.txt', status: 'vectorizing' },
      { filename: 'secret.eml', status: 'error', code: 'mail_encrypted' },
      { filename: 'plan.txt', status: 'extracted', code: 'not_saved' },
      { filename: 'old.txt', status: 'error', code: 'a_newer_reason' },
    ])
    expect(error.mock.calls).toEqual([
      [`secret.eml: ${failure.mail_encrypted}`],
      [`plan.txt: ${failure.not_saved}`],
      [de.fileSelection.readFailed.replace('{name}', 'old.txt')],
    ])
  })

  it('names the minute after the limit frees, so trying at that time works', () => {
    const { ofRequest } = refusalIn('en')
    const noon = RESET_AT - 30

    // 12:00:30 frees within the minute of 12:00, which the page must not name.
    expect(ofRequest(refused('rate_limited', { resetAt: RESET_AT }), OTHERWISE)).toBe(
      `Your limit for reading files is used up for now. Files can be read again from ${written('en', noon + 60)}.`
    )
    // The last second that is still refused is 12:00:00 itself.
    expect(ofRequest(refused('rate_limited', { resetAt: noon }), OTHERWISE)).toContain(
      written('en', noon + 60)
    )
    expect(ofRequest(refused('rate_limited', { resetAt: noon - 1 }), OTHERWISE)).toContain(
      written('en', noon)
    )
  })

  it.each([null, '1800000000', 0, -5, Number.NaN, Number.POSITIVE_INFINITY])(
    'reads a time that is none as a limit that stays: %s',
    (resetAt) => {
      const { ofRequest } = refusalIn('en')
      expect(ofRequest(refused('rate_limited', { resetAt }), OTHERWISE)).toBe(
        'Your limit for reading files is used up. Move to a larger plan to have more files read.'
      )
    }
  )

  it('names both reasons when an older server does not say which one it is', () => {
    expect(refusalIn('en').ofRequest(refused(), OTHERWISE)).toBe(
      'Your limit for reading files or your usage budget is used up.'
    )
  })

  it('takes no time from a refusal that is not about the limit', () => {
    const { ofRequest, ofFile } = refusalIn('en')
    expect(ofRequest(refused('budget_used_up', { resetAt: RESET_AT }), OTHERWISE)).toBe(
      'Your usage budget is used up. Files can be read again as soon as there is budget.'
    )
    expect(ofFile({ filename: 'a.zip', code: 'type_refused', resetAt: RESET_AT })).toBe(
      'a.zip: this kind of file cannot be added.'
    )
  })

  it.each([undefined, 'a_newer_reason'])('says that a file was not added for %s', (code) => {
    const { ofFile } = refusalIn('en')
    expect(ofFile({ filename: 'a.pdf', code })).toBe('a.pdf: the file could not be added.')
  })

  it('names the file of an upload, and the ones a used-up limit refuses with it', () => {
    const { sayUpload } = refusalIn('en')
    const picked = [{ name: 'a.pdf' }, { name: 'b.pdf' }]

    sayUpload(refused('rate_limited', { resetAt: RESET_AT }), picked)
    sayUpload(new ApiError(400, 'A sentence of the server', 'type_refused'), [picked[0]])
    sayUpload(new ApiError(400, 'A sentence of the server', 'empty'), [picked[0]])
    sayUpload(new ApiError(413, 'Request Entity Too Large'), [picked[0]])
    sayUpload(new ApiError(500, 'A sentence of the server'), [picked[0]])
    sayUpload(new TypeError('Failed to fetch'), [picked[0]])

    expect(error.mock.calls).toEqual([
      [
        `a.pdf, b.pdf: your limit for reading files is used up for now. Files can be read again from ${written('en', RESET_AT + 30)}.`,
        LIMIT_TOAST_MS,
      ],
      ['a.pdf: this kind of file cannot be added.'],
      ['a.pdf: the file is empty. If it sits in a cloud folder, download it first.'],
      ['a.pdf: the file is too large.'],
      ['a.pdf: the file could not be added.'],
      ['a.pdf: the file could not be added.'],
    ])
  })

  it('says a refusal about the account that names no file reason as one about the account', () => {
    const { sayUpload } = refusalIn('en')
    sayUpload(refused('budget_used_up'), [{ name: 'a.pdf' }])
    sayUpload(refused(), [{ name: 'a.pdf' }])

    expect(error.mock.calls).toEqual([
      [
        'Your usage budget is used up. Files can be read again as soon as there is budget.',
        LIMIT_TOAST_MS,
      ],
      ['Your limit for reading files or your usage budget is used up.', LIMIT_TOAST_MS],
    ])
  })

  it.each(Object.keys(messages) as Locale[])(
    'says a broken transfer without the words of the server in %s',
    (l) => {
      const { ofTransfer } = refusalIn(l)
      const picked = ['a.pdf', 'b.pdf', 'c.pdf', 'd.pdf'].map((name) => ({ name }))
      const codes = [
        'too_large',
        'forbidden',
        'gateway',
        'server_error',
        'network',
        'transfer_stalled',
        'server_timeout',
        'invalid_response',
        'http_error',
      ] as const
      for (const code of codes) {
        const sentence = ofTransfer(new UploadFailedError(code, 'SERVER WORDS', 502, 89), picked)
        expect(sentence).toContain('a.pdf, b.pdf, c.pdf')
        expect(sentence).not.toMatch(/SERVER WORDS|fileSelection\.|[{}]/)
      }
      expect(ofTransfer(new TypeError('SERVER WORDS'), picked)).toBe(
        messages[l].fileSelection.uploadInterrupted
      )
    }
  )

  it('knows which refusals are about the account and not about the one file', () => {
    expect(isAboutLimit(refused('rate_limited'))).toBe(true)
    expect(isAboutLimit(refused('budget_used_up'))).toBe(true)
    expect(isAboutLimit(refused())).toBe(true)
    expect(isAboutLimit(FILE)).toBe(true)
    expect(isAboutLimit(STORAGE)).toBe(true)
    expect(isAboutLimit({ filename: 'a.pdf', code: 'storage_full' })).toBe(true)

    expect(isAboutLimit({ filename: 'a.zip', code: 'type_refused' })).toBe(false)
    expect(isAboutLimit({ filename: 'a.bin' })).toBe(false)
    expect(isAboutLimit(new TypeError('Failed to fetch'))).toBe(false)
    expect(isAboutLimit(null)).toBe(false)
  })
})
