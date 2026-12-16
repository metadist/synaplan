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
 * Sends an email address and a plan to the payment page of pay first: the
 * start page and the plan step of the register page both end here. The
 * account is made after the payment, and the browser that paid is signed
 * in on the welcome page.
 */
export function usePayFirstStart() {
  const { t } = useI18n()
  const router = useRouter()
  const { getToken } = useSignupChallenge()

  const email = ref('')
  const busy = ref(false)
  const message = ref('')

  async function startPayment(plan: string): Promise<void> {
    if (busy.value) return
    busy.value = true
    message.value = ''
    try {
      const challengeToken = await getToken('checkout_start')
      const started = await checkoutApi.start(email.value.trim(), plan, challengeToken)
      window.location.assign(started.checkoutUrl)
    } catch (err) {
      if (err instanceof ApiError && err.code === 'PAY_FIRST_OFF') {
        void router.replace('/register')
        return
      }
      const key = err instanceof ApiError ? MESSAGE_FOR_CODE[err.code ?? ''] : undefined
      message.value = t(key ?? 'auth.start.unavailable')
    } finally {
      busy.value = false
    }
  }

  return { email, busy, message, startPayment }
}
