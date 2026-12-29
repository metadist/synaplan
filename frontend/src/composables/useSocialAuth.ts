/**
 * MOBILE-APP SEAM: shared social sign-in logic (provider catalogue + the
 * provider round trip), extracted from `RegisterView` so the post-purchase
 * onboarding account step can reuse it without duplicating the native/web
 * branching.
 *
 * - Web: full-page redirect to the backend's provider login route (the
 *   returned promise never resolves `true`; the page navigates away).
 * - Native shell: providers block embedded WebViews, so OAuth runs in the
 *   system browser (deep-link handoff), except Sign in with Apple on iOS,
 *   which must use the native sheet (App Review Guideline 4.8).
 */
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useConfigStore } from '@/stores/config'
import { useAuthStore } from '@/stores/auth'
import { isNativeApp, getNativePlatform } from '@/services/api/nativeRuntime'
import { startNativeOAuth } from '@/services/api/nativeOAuth'
import { startNativeAppleSignIn } from '@/services/api/nativeAppleAuth'
import { setPendingRedirect } from '@/utils/pendingAuthRedirect'
import { oauthErrorText } from '@/utils/oauthErrorMessage'
import { referralClickId } from '@/utils/referralClick'
import { useSignupChallenge } from './useSignupChallenge'

export interface SocialProvider {
  id: string
  name: string
  enabled: boolean
  icon: string
  auto_redirect?: boolean
  /** True when an administrator set the enterprise login button text. */
  custom_label?: boolean
}

/** A sign-in partner's id is `partner/<slug>` (`GET /api/v1/auth/providers`). */
export function isPartnerProvider(id: string): boolean {
  return id.startsWith('partner/')
}

async function fetchProviders(baseUrl: string): Promise<SocialProvider[]> {
  try {
    const response = await fetch(`${baseUrl}/api/v1/auth/providers`)
    const data = await response.json()
    return data.providers || []
  } catch (e) {
    console.error('Failed to load social providers:', e)
    return []
  }
}

/** The query of a web provider start: language, human check, admission and referral. */
function webStartQuery(
  language: string,
  challenge: string,
  admission?: { plan?: string; code?: string }
): URLSearchParams {
  const params = new URLSearchParams({ language })
  if (challenge) params.set('challenge', challenge)
  if (admission?.plan) params.set('plan', admission.plan)
  if (admission?.code) params.set('code', admission.code)
  const referral = referralClickId()
  if (referral) params.set('referralClickId', referral)
  return params
}

export function useSocialAuth() {
  const config = useConfigStore()
  const authStore = useAuthStore()
  const { locale, t } = useI18n()
  const {
    getToken: getChallengeToken,
    isEnabled: challengeEnabled,
    prepare: prepareChallenge,
  } = useSignupChallenge()

  const providers = ref<SocialProvider[]>([])
  /** Listed sign-in partners (`partner/<slug>`), shown apart from the others. */
  const partners = ref<SocialProvider[]>([])
  /** Provider-flow error, cleared on the next attempt. Empty = no error. */
  const error = ref('')
  /** True while a native provider round trip is in flight. */
  const busy = ref(false)

  async function loadProviders(): Promise<void> {
    const all = await fetchProviders(config.appBaseUrl)
    providers.value = all.filter((provider) => !isPartnerProvider(provider.id))
    partners.value = all.filter((provider) => isPartnerProvider(provider.id))
    // Solve the human check while the person picks a provider, so the
    // provider page opens at the click instead of after the check.
    if (all.length > 0) prepareChallenge('signup')
  }

  /**
   * Run the provider sign-in. `redirect` (a same-origin path) survives the
   * OAuth round trip via the pending-redirect stash.
   *
   * Returns `true` only when the session was established in-place (native
   * flow); a user-dismissed sheet/browser returns `false` without setting
   * `error`. On the web this navigates away and never returns `true`.
   */
  async function signInWith(
    provider: string,
    redirect?: string,
    admission?: { plan?: string; code?: string }
  ): Promise<boolean> {
    // OAuth round-trip strips the SPA's URL state, so stash the intent
    // for OAuthCallback to pick up. setPendingRedirect validates internally.
    if (redirect) setPendingRedirect(redirect)

    if (isNativeApp()) {
      error.value = ''
      busy.value = true
      try {
        // iOS must use the native Sign-in-with-Apple sheet (Guideline 4.8).
        // That request already carries an Apple-signed identity token, so it
        // is the one path without a human-check token. Every other provider,
        // including Apple on Android, solves the check here and passes the
        // token on the system-browser start URL.
        const appleSheet = 'apple' === provider && 'ios' === getNativePlatform()
        let challenge = ''
        if (!appleSheet) {
          challenge = await getChallengeToken('signup')
          if (challengeEnabled && '' === challenge) {
            error.value = t('auth.signupBlocked.challengeFailed')
            return false
          }
        }
        const result = appleSheet
          ? await startNativeAppleSignIn(admission)
          : admission
            ? await startNativeOAuth(provider, challenge, admission)
            : await startNativeOAuth(provider, challenge)
        if (!result.success) {
          // A user-dismissed browser is a silent cancellation, not an error.
          if (!result.cancelled) {
            console.error('Native sign-in failed:', result.errorCode, result.error)
            error.value = oauthErrorText(t, result) ?? t('auth.signupBlocked.loginFailed')
          }
          return false
        }
        // Tokens are stored — verify the session via the store so the reactive
        // auth state + config (guest → authenticated) update everywhere.
        const ok = await authStore.handleOAuthCallback()
        if (!ok) {
          error.value = t('auth.signupBlocked.loginFailed')
          return false
        }
        return true
      } finally {
        busy.value = false
      }
    }

    // The human check runs before the redirect; the server records it in the
    // signed OAuth state and refuses a NEW account on the callback without it.
    const challenge = await getChallengeToken('signup')
    const params = webStartQuery(String(locale.value), challenge, admission)
    window.location.href = `${config.appBaseUrl}/api/v1/auth/${provider}/login?${params}`
    return false
  }

  return { providers, partners, loadProviders, signInWith, error, busy }
}
