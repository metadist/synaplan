import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useConfigStore } from '@/stores/config'
import { setPendingRedirect } from '@/utils/pendingAuthRedirect'
import { isSelfSignupOpen } from '@/utils/selfSignup'
import { rememberDesktopConnect } from './resume'

/** Why an account cannot have a key yet. */
export type ConnectBlocker = 'plan' | 'unverified'

/**
 * The account side of /connect/desktop and /connect/coding: who is signed in,
 * whether that account may connect a computer, and the ways to sign in, sign up or switch
 * account that lead back to the page.
 */
export function useConnectAccount() {
  const route = useRoute()
  const router = useRouter()
  const authStore = useAuthStore()
  const config = useConfigStore()

  const signedIn = computed(() => authStore.isAuthenticated)
  /** Which account this is; `null` when nobody is signed in. */
  const identity = computed(() => authStore.user?.id ?? null)
  const userEmail = computed(() => authStore.user?.email ?? '')
  const signupOpen = computed(() => isSelfSignupOpen(config.auth))
  const plansHref = computed(() => router.resolve('/subscription').href)

  /**
   * The server enforces the same on the exchange; knowing it here spares the
   * person a refused attempt.
   */
  const blocker = computed<ConnectBlocker | null>(() => {
    if (!authStore.isPro) return 'plan'
    if (authStore.user?.emailVerified === false) return 'unverified'
    return null
  })

  function toAuth(path: '/login' | '/register'): void {
    const redirect = route.fullPath
    setPendingRedirect(redirect)
    // A confirmation mail opens another tab; this reaches the sign-in there.
    rememberDesktopConnect(redirect)
    void router.push({ path, query: { redirect } })
  }

  async function useAnotherAccount(): Promise<void> {
    const redirect = route.fullPath
    await authStore.logout()
    setPendingRedirect(redirect)
    void router.push({ path: '/login', query: { redirect } })
  }

  /** A plan bought or an address confirmed in another tab shows up after this. */
  function refresh(): Promise<void> {
    return authStore.refreshUser()
  }

  return {
    signedIn,
    identity,
    userEmail,
    signupOpen,
    plansHref,
    blocker,
    toAuth,
    useAnotherAccount,
    refresh,
  }
}
