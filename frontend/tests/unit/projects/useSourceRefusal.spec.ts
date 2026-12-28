import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { isAboutLimit, useSourceRefusal, type SourceRefusal } from '@/composables/useSourceRefusal'
import { ApiError } from '@/services/api/httpClient'
import de from '@/i18n/locales/de/chat.json'
import en from '@/i18n/locales/en/chat.json'
import es from '@/i18n/locales/es/chat.json'
import fr from '@/i18n/locales/fr/chat.json'
import tr from '@/i18n/locales/tr/chat.json'
import { RESET_AT } from './fixtures'

/** What the account can do about a used-up limit. */
const plan = vi.hoisted(() => ({ billing: true, canBuy: true, level: 'NEW' }))

vi.mock('@/stores/auth', () => ({ useAuthStore: () => ({ userLevel: plan.level }) }))
vi.mock('@/stores/config', () => ({
  useConfigStore: () => ({ billing: { enabled: plan.billing } }),
}))
vi.mock('@/composables/usePartnerPlan', () => ({ canBuyPlan: () => plan.canBuy }))

const messages = { de, en, es, fr, tr }
type Locale = keyof typeof messages

const OTHERWISE = 'projects.files.errorUpload'
const FILE = { filename: 'plan.pdf', error: 'Rate limit exceeded', code: 'rate_limited' }

function refusalIn(locale: Locale): SourceRefusal {
  let refusal!: SourceRefusal
  const Host = defineComponent({
    setup() {
      refusal = useSourceRefusal()
      return () => h('div')
    },
  })
  const i18n = createI18n({ legacy: false, locale, messages })
  mount(Host, { global: { plugins: [i18n] } }).unmount()
  return refusal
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

describe('useSourceRefusal', () => {
  beforeEach(() => {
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
      expect(sentence).not.toMatch(/projects\.files/)
    }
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
    expect(ofFile({ filename: 'a.zip', error: '', code: 'type_refused', resetAt: RESET_AT })).toBe(
      'a.zip: this kind of file cannot be added.'
    )
  })

  it.each([undefined, 'a_newer_reason'])('says that a file was not added for %s', (code) => {
    const { ofFile } = refusalIn('en')
    expect(ofFile({ filename: 'a.pdf', error: 'A sentence of the server', code })).toBe(
      'a.pdf: the file could not be added.'
    )
    expect(ofFile({ filename: '', error: '', code })).toBe('the file could not be added.')
  })

  it('knows which refusals are about the limit or the budget', () => {
    expect(isAboutLimit(refused('rate_limited'))).toBe(true)
    expect(isAboutLimit(refused('budget_used_up'))).toBe(true)
    expect(isAboutLimit(refused())).toBe(true)
    expect(isAboutLimit(FILE)).toBe(true)

    expect(isAboutLimit(new ApiError(409, '', 'storage_full'))).toBe(false)
    expect(isAboutLimit({ filename: 'a.zip', error: '', code: 'type_refused' })).toBe(false)
    expect(isAboutLimit({ filename: 'a.bin', error: '' })).toBe(false)
    expect(isAboutLimit(new TypeError('Failed to fetch'))).toBe(false)
    expect(isAboutLimit(null)).toBe(false)
  })
})
