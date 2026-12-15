import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  captureReferralClick,
  forgetReferralClick,
  referralClickId,
  withReferralClick,
} from '@/utils/referralClick'

function visit(href: string) {
  const history = { state: { k: 1 }, replaceState: vi.fn() }
  captureReferralClick({ href }, history)
  return history
}

describe('referralClick', () => {
  afterEach(() => forgetReferralClick())

  it('keeps a well-formed click id and removes it from the address', () => {
    const history = visit('https://web.example/start?plan=CORE&dub_id=Rk4jQnU2tV9xLb1A#top')

    expect(referralClickId()).toBe('Rk4jQnU2tV9xLb1A')
    expect(history.replaceState).toHaveBeenCalledWith({ k: 1 }, '', '/start?plan=CORE#top')
  })

  it('drops a malformed click id but still cleans the address', () => {
    const history = visit('https://web.example/start?dub_id=%3Cscript%3E')

    expect(referralClickId()).toBeUndefined()
    expect(history.replaceState).toHaveBeenCalledWith({ k: 1 }, '', '/start')
  })

  it('leaves an address without a click id alone', () => {
    const history = visit('https://web.example/start?plan=PRO')

    expect(referralClickId()).toBeUndefined()
    expect(history.replaceState).not.toHaveBeenCalled()
  })

  it('adds the click id to an OAuth start URL only when there is one', () => {
    const start = 'https://web.example/api/v1/auth/google/login?language=en'
    expect(withReferralClick(start)).toBe(start)

    visit('https://web.example/?dub_id=Rk4jQnU2tV9xLb1A')
    expect(withReferralClick(start)).toBe(`${start}&referralClickId=Rk4jQnU2tV9xLb1A`)
    expect(withReferralClick('https://web.example/x')).toBe(
      'https://web.example/x?referralClickId=Rk4jQnU2tV9xLb1A'
    )
  })
})
