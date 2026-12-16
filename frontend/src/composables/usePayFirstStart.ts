import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { checkoutApi } from '@/services/api/checkoutApi'
import { ApiError } from '@/services/api/httpClient'
import { useSignupChallenge } from '@/composables/useSignupChallenge'

const MESSAGE_FOR_CODE: Record<string, string> = {
  PAY_FIRST_EMAIL_INVALID: 'auth.start.emailInvalid',
  PAY_FIRST_PLAN_INVALID: 'auth.start.planInvalid',
  PAY_FIRST_RATE_LIMITED: 'auth.start.busy',
  PAY_FIRST_UNAVAILABLE: 'auth.start.unavailable',
  SIGNUP_PAUSED: 'auth.start.paused',
  SIGNUP_CHALLENGE_FAILED: 'auth.start.unavailable',
}

/**
 * The checkout request sent last on this page, from any form. Each answer
 * sets the one nonce cookie the welcome page signs in with, so a request
 * waits until the one before it has its answer: the cookie that stays is
 * always the one of the latest request, also when a person changed the
 * plan while a payment page was still being made.
 */
let lastRequest: Promise<unknown> = Promise.resolve()

function inTurn<T>(request: () => Promise<T>): Promise<T> {
  const turn = lastRequest.then(request)
  lastRequest = turn.catch(() => undefined)
  return turn
}

/**
 * Sends an email address and a plan to the payment page of pay first: the
 * start page and the plan step of the register page both end here. The
 * account is made after the payment, and the browser that paid is signed
 * in on the welcome page.
 *
 * Only the latest attempt may lead anywhere. {@link cancel} drops the one
 * that is under way: the form calls it when its plan changes or when it
 * goes away, so an answer for a plan the person no longer wants never opens
 * a payment page.
 */
export function usePayFirstStart() {
  const { t } = useI18n()
  const router = useRouter()
  const { getToken } = useSignupChallenge()

  const email = ref('')
  const busy = ref(false)
  const message = ref('')
  /** The number of the attempt whose answer still counts. */
  let attempt = 0

  function cancel(): void {
    attempt += 1
    busy.value = false
  }

  async function startPayment(plan: string): Promise<void> {
    if (busy.value) return
    const mine = ++attempt
    busy.value = true
    message.value = ''
    try {
      const started = await inTurn(async () => {
        if (mine !== attempt) return null
        const challengeToken = await getToken('checkout_start')
        if (mine !== attempt) return null
        return checkoutApi.start(email.value.trim(), plan, challengeToken)
      })
      if (started === null || mine !== attempt) return
      window.location.assign(started.checkoutUrl)
    } catch (err) {
      if (mine !== attempt) return
      if (err instanceof ApiError && err.code === 'PAY_FIRST_OFF') {
        // The operator switched pay first off after this page loaded. The
        // configuration this page holds still says on, so the register page
        // is loaded afresh: it then offers the register form.
        window.location.assign(router.resolve('/register').href)
        return
      }
      const key = err instanceof ApiError ? MESSAGE_FOR_CODE[err.code ?? ''] : undefined
      message.value = t(key ?? 'auth.start.unavailable')
    } finally {
      if (mine === attempt) busy.value = false
    }
  }

  return { email, busy, message, startPayment, cancel }
}
