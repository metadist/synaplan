import { describe, expect, it } from 'vitest'
import { loadAllMessages } from '@/i18n/loadAllMessages'

/**
 * The browser tab on the two pages Stripe returns to.
 *
 * A subscription and a one-time top-up both come back there, so the tab names
 * the payment, as the page does, and never the subscription: leaving a
 * checkout cancels no subscription, and a top-up starts none.
 */

const LOCALES = ['en', 'de', 'es', 'fr', 'tr'] as const

interface PaymentReturnMessages {
  pageTitles: { subscriptionSuccess: string; subscriptionCancel: string }
  subscription: { success: { title: string }; cancel: { title: string } }
}

const messagesOf = (locale: (typeof LOCALES)[number]): PaymentReturnMessages =>
  loadAllMessages(locale) as unknown as PaymentReturnMessages

/** The heading ends in an exclamation mark, a tab title does not. */
const withoutExclamation = (text: string): string => text.replace(/[¡!]/g, '').trim()

describe('the tab titles of the payment return pages', () => {
  it.each(LOCALES)('says what the cancel page says in %s', (locale) => {
    const { pageTitles, subscription } = messagesOf(locale)

    expect(pageTitles.subscriptionCancel).toBe(subscription.cancel.title)
  })

  it.each(LOCALES)('says what the success page says in %s', (locale) => {
    const { pageTitles, subscription } = messagesOf(locale)

    expect(pageTitles.subscriptionSuccess).toBe(withoutExclamation(subscription.success.title))
  })
})
