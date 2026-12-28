import { describe, expect, it } from 'vitest'
import { defineComponent, h } from 'vue'
import { mount } from '@vue/test-utils'
import { createI18n } from 'vue-i18n'
import { useSourceRefusal, type SourceRefusal } from '@/composables/useSourceRefusal'
import { ApiError } from '@/services/api/httpClient'
import de from '@/i18n/locales/de/chat.json'
import en from '@/i18n/locales/en/chat.json'
import es from '@/i18n/locales/es/chat.json'
import fr from '@/i18n/locales/fr/chat.json'
import tr from '@/i18n/locales/tr/chat.json'

const messages = { de, en, es, fr, tr }
type Locale = keyof typeof messages

/** 15 January 2027 wherever the test runs. */
const RESET_AT = 1_800_000_000
const OTHERWISE = 'projects.files.errorUpload'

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

describe('useSourceRefusal', () => {
  it.each<[Locale, string, string, string]>([
    ['de', '15.01.2027', 'größeren Plan', 'Nutzungsguthaben'],
    ['en', '01/15/2027', 'larger plan', 'usage budget'],
    ['es', '15/01/2027', 'plan más grande', 'presupuesto de uso'],
    ['fr', '15/01/2027', 'offre plus grande', 'budget d’utilisation'],
    ['tr', '15.01.2027', 'büyük bir plana', 'Kullanım bütçen'],
  ])('tells the three reasons apart in %s', (locale, day, plan, budget) => {
    const { ofRequest, ofFile } = refusalIn(locale)
    const file = { filename: 'plan.pdf', error: 'Rate limit exceeded', code: 'rate_limited' }
    const forGood = [ofRequest(refused('rate_limited'), OTHERWISE), ofFile(file)]
    const forNow = [
      ofRequest(refused('rate_limited', { resetAt: RESET_AT }), OTHERWISE),
      ofFile({ ...file, resetAt: RESET_AT }),
    ]

    for (const sentence of forGood) {
      expect(sentence).toContain(plan)
      expect(sentence).not.toContain('2027')
    }
    for (const sentence of forNow) {
      expect(sentence).toContain(day)
      expect(sentence).not.toContain(plan)
    }
    expect(forGood[1]).toContain('plan.pdf')
    expect(forNow[1]).toContain('plan.pdf')
    expect(ofRequest(refused('budget_used_up'), OTHERWISE)).toContain(budget)
  })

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
})
