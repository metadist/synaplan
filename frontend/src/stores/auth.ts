// synaplan-ui/src/stores/auth.ts
// Cookie-based authentication store
import { defineStore } from 'pinia'
import { ref, computed, watch } from 'vue'
import {
  authService,
  type AuthUser,
  type ImpersonatorInfo,
  type SignOut,
} from '@/services/authService'
import { useConfigStore } from '@/stores/config'
import { isPaidLevel } from '@/utils/accountLevels'
import { clearPendingRedirect } from '@/utils/pendingAuthRedirect'
import { beginSessionTeardown, endSessionTeardown } from '@/services/sessionTeardown'
import {
  disconnectRealtime,
  endIncognitoSession,
  warnOfUnconfirmedSignOut,
} from '@/services/signOutSteps'
import { redeemPendingIapPurchaseAfterAuth } from '@/services/iapPostAuthRedemption'
import { syncAccountLanguage } from '@/services/accountLanguage'
import { forgetGuestChatToKeep, keepGuestChatAfterSignIn } from '@/services/guestChatHandover'
import {
  announcePrincipal,
  onPrincipalAnnounced,
  type AuthPrincipal,
} from '@/services/authPrincipal'
import { forgetDrafts, setDraftAccount } from '@/services/draftStorage'
import { leaveForSignIn, leaveSignInForm } from '@/services/otherTabNavigation'

export type User = AuthUser
export type { ImpersonatorInfo } from '@/services/authService'

// Promise that resolves when initial auth check is complete. Until then this
// tab may not know its own account: what another tab says about the account
// waits for it, or two tabs that load at the same time look like a change.
let authReadyResolve: (() => void) | null = null
export const authReady = new Promise<void>((resolve) => {
  authReadyResolve = resolve
})

type RegistrationState = {
  loading: { value: boolean }
  error: { value: string | null }
  errorCode: { value: string | null }
  clearError: () => void
}

async function submitRegistration(
  email: string,
  password: string,
  challengeToken: string | undefined,
  language: string | undefined,
  admission: { plan?: string; code?: string } | undefined,
  state: RegistrationState
): Promise<{ success: boolean; mailDelivered: boolean }> {
  state.loading.value = true
  state.clearError()

  try {
    const result = await authService.register(email, password, challengeToken, language, admission)
    if (result.success) {
      return { success: true, mailDelivered: result.mailDelivered !== false }
    }
    state.error.value = result.error || 'Registration failed'
    state.errorCode.value = result.code ?? null
    return { success: false, mailDelivered: true }
  } catch {
    state.error.value = 'Network error'
    return { success: false, mailDelivered: true }
  } finally {
    state.loading.value = false
  }
}

export const useAuthStore = defineStore('auth', () => {
  // State
  const user = ref<User | null>(null)
  const impersonator = ref<ImpersonatorInfo | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)
  const errorCode = ref<string | null>(null)
  const initialized = ref(false)

  let applyingRemotePrincipal = false
  /** The last thing another tab said while this one was still following the one before. */
  let waitingPrincipal: AuthPrincipal | null = null

  function currentPrincipalId(): number | null {
    return user.value?.id ?? null
  }

  // What somebody typed and did not send belongs to their account.
  watch(currentPrincipalId, setDraftAccount, { immediate: true, flush: 'sync' })

  function publishPrincipal(signedOut = false) {
    if (applyingRemotePrincipal) return
    announcePrincipal({ userId: currentPrincipalId(), signedOut })
  }

  async function applyRemotePrincipal(principal: AuthPrincipal) {
    if (user.value === null) await authReady
    if (applyingRemotePrincipal) {
      waitingPrincipal = principal
      return
    }
    if (principal.userId === currentPrincipalId()) return
    applyingRemotePrincipal = true
    try {
      if (principal.signedOut) {
        user.value = null
        impersonator.value = null
        await leaveForSignIn()
      }
      await resetUserScopedClientState()
      const currentUser = await authService.getCurrentUser()
      if (currentUser) {
        await syncFromAuthService()
        await useConfigStore().reload()
        if (!principal.signedOut) await leaveSignInForm()
      } else {
        user.value = null
        impersonator.value = null
      }
    } catch (err) {
      console.warn('Cross-tab auth sync failed', err)
      user.value = null
      impersonator.value = null
    } finally {
      applyingRemotePrincipal = false
      const next = waitingPrincipal
      waitingPrincipal = null
      if (next) void applyRemotePrincipal(next)
    }
  }

  onPrincipalAnnounced((principal) => {
    // At once: what somebody typed does not wait for the server's answer.
    if (principal.signedOut) forgetDrafts()
    void applyRemotePrincipal(principal)
  })

  // Computed
  const isAuthenticated = computed(() => !!user.value)
  const userLevel = computed(() => user.value?.level || 'NEW')
  /**
   * The CURRENT principal's admin flag. While impersonating, this reflects
   * the IMPERSONATED user (typically false), so route guards correctly stop
   * the admin from navigating to /admin while in another user's shoes.
   */
  const isAdmin = computed(() => user.value?.isAdmin === true || user.value?.level === 'ADMIN')
  /**
   * True whenever an admin is operating as another user. Drives the
   * impersonation banner. It does not make the impersonated account an
   * admin: route guards keep using `isAdmin`.
   */
  const isImpersonating = computed(() => impersonator.value !== null)
  /**
   * Provider dumps in the chat error notice and the full-screen error view.
   * True for an admin on their own session, and for an admin who is
   * impersonating. False for the account being viewed: that person cannot
   * turn this on, and the server does not send the dump to them.
   */
  const canSeeAdminDiagnostics = computed(() => isAdmin.value || isImpersonating.value)
  // Every paid level, every level when billing is off, and an administrator.
  const isPro = computed(() => {
    const config = useConfigStore()
    return !config.billing.enabled || isAdmin.value || isPaidLevel(userLevel.value)
  })

  /**
   * Mirror the authService's in-memory state onto the Pinia store.
   * Centralised so we can't accidentally update one and forget the other.
   */
  async function syncFromAuthService(): Promise<void> {
    user.value = authService.getUser().value
    impersonator.value = authService.getImpersonator().value
    if (user.value) endSessionTeardown()
    publishPrincipal()
    if (user.value && impersonator.value === null) {
      // Every way of signing in ends here: the guest chat of this browser,
      // if there is one, moves into this account and no other (§0 #210).
      const signedInAs = user.value.id
      void keepGuestChatAfterSignIn(
        signedInAs,
        () => user.value?.id === signedInAs && impersonator.value === null
      )
    }
    if (!user.value || !('language' in user.value)) return
    try {
      await syncAccountLanguage(user.value.language ?? null, {
        persistUnset: impersonator.value === null,
      })
    } catch (err) {
      console.warn('Account language sync failed', err)
    }
  }

  /**
   * Wipe any per-user client state that would otherwise survive a principal
   * swap (login, logout, start/stop impersonation, auth failure, revoke-all).
   *
   * Issue #999: `activeChatId` is persisted in localStorage under
   * `synaplan_active_chat_id`. Without this reset, an admin's last chat id
   * leaks into the impersonated user's session, ChatView tries to load it,
   * the backend returns 404 because the impersonated user does not own the
   * chat, and the UI surfaces "Der Chat existiert nicht mehr".
   *
   * Stores are loaded via dynamic import to avoid a circular dependency:
   * the chats store imports the auth service which is initialised from this
   * store.
   */
  async function resetUserScopedClientState(): Promise<void> {
    const [
      { useChatsStore },
      { useHistoryStore },
      { clearSseToken },
      { useMemoriesStore },
      { useFeedbackStore },
      { useChatModelPickStore },
      { useSmartSearchStore },
      { resetIncomingCount },
      { useCommandsStore },
      { useProjectsStore },
    ] = await Promise.all([
      import('./chats'),
      import('./history'),
      import('@/services/api/chatApi'),
      import('./userMemories'),
      import('./userFeedback'),
      import('./chatModelPick'),
      import('./smartSearch'),
      import('@/composables/useLibraryLinks'),
      import('./commands'),
      import('./projects'),
    ])
    useChatsStore().$reset()
    useHistoryStore().clear()
    useMemoriesStore().$reset()
    useFeedbackStore().$reset()
    useChatModelPickStore().clear()
    useSmartSearchStore().reset()
    useCommandsStore().reset()
    useProjectsStore().reset()
    resetIncomingCount()
    clearSseToken()
  }

  /**
   * Tear down the realtime client and its per-user subscriptions on a principal
   * swap (impersonation start/stop). Unlike `logout()`, the two impersonation
   * paths previously kept the Centrifugo client alive, so a subscription minted
   * for the *previous* principal's `user:{id}` channel kept 403-ing forever
   * against the new access cookie (#1381). Dropping the client here forces a
   * fresh connection + subscription for the new principal.
   */
  async function teardownRealtimeState(): Promise<void> {
    const [{ useMediaJobsStore }, { useRealtimeStore }] = await Promise.all([
      import('./mediaJobs'),
      import('@/stores/realtime'),
    ])
    useMediaJobsStore().unsubscribe()
    await useRealtimeStore().disconnect()
  }

  /** Re-open the per-user realtime subscription for the current principal. */
  async function resubscribeRealtimeState(): Promise<void> {
    const userId = user.value?.id
    if (userId == null || userId <= 0) return
    const { useMediaJobsStore } = await import('./mediaJobs')
    await useMediaJobsStore().subscribe(userId)
  }

  /**
   * Drain cookie-refreshes that are already on the wire. Must run AFTER
   * `beginAuthMutation()`: new refreshes park on the lock, and each pool now
   * only records an in-flight promise once it has passed that wait, so joining
   * these cannot deadlock. A fetch that started before the lock still carries
   * pre-swap cookies — its Set-Cookie has to land before the swap response.
   */
  async function settleInFlightRefreshes(): Promise<void> {
    const [{ getInFlightRefresh: httpRefresh }, chatApi, apiService] = await Promise.all([
      import('@/services/api/httpClient'),
      import('@/services/api/chatApi'),
      import('@/services/apiService'),
    ])
    const pending = [
      httpRefresh(),
      chatApi.getInFlightRefresh(),
      authService.getInFlightRefresh(),
      apiService.getInFlightRefresh(),
    ]
    await Promise.all(
      pending.map(async (inFlight) => {
        if (!inFlight) return
        try {
          await inFlight
        } catch {
          // A failed stale refresh must not abort login / impersonation.
        }
      })
    )
  }

  // Actions
  async function login(email: string, password: string, challengeToken?: string): Promise<boolean> {
    loading.value = true
    clearError()

    const { beginAuthMutation, endAuthMutation } = await import('@/services/api/httpClient')
    // Same cookie-swap lock as impersonation: a stale refresh landing after this
    // POST would 401, and logout() would clear the hint of the new session.
    beginAuthMutation()
    try {
      await settleInFlightRefreshes()

      const result = await authService.login(email, password, challengeToken)

      if (result.success) {
        await resetUserScopedClientState()
        await syncFromAuthService()
        const { useGuestStore } = await import('./guest')
        useGuestStore().$reset()
        await useConfigStore().reload()
        // MOBILE-APP SEAM: link a signed-out store purchase to the freshly
        // authenticated account (no-op unless a redemption is pending).
        void redeemPendingIapPurchaseAfterAuth()
        return true
      } else {
        error.value = result.error || 'Login failed'
        errorCode.value = result.code ?? null
        return false
      }
    } catch (err) {
      console.error('Login failed after successful auth:', err)
      error.value = 'Network error'
      return false
    } finally {
      endAuthMutation()
      loading.value = false
    }
  }

  function register(
    email: string,
    password: string,
    challengeToken?: string,
    language?: string,
    admission?: { plan?: string; code?: string }
  ): Promise<{ success: boolean; mailDelivered: boolean }> {
    return submitRegistration(email, password, challengeToken, language, admission, {
      loading,
      error,
      errorCode,
      clearError,
    })
  }

  async function logout(silent = false): Promise<void> {
    await endIncognitoSession()

    // Before anything is cleared: from here until the browser leaves this page
    // an unauthenticated state is the expected state, and nothing may navigate
    // on its own or keep talking to protected endpoints. See sessionTeardown.
    beginSessionTeardown()

    // A session that has ended keeps what the person typed until they are back.
    if (!silent) forgetDrafts()

    // Clear user immediately to prevent any auth checks during logout
    user.value = null
    impersonator.value = null
    publishPrincipal(!silent)
    loading.value = true
    // Drop any in-flight deep-link intent so a stale entry can't hijack the next login.
    clearPendingRedirect()
    // A guest chat still waiting to be kept goes to nobody else who signs in here.
    forgetGuestChatToKeep()

    // Wipe all user-scoped client state; non-fatal, teardown proceeds regardless.
    try {
      await resetUserScopedClientState()
    } catch (cleanupErr) {
      console.warn('User state cleanup failed during logout', cleanupErr)
    }

    await disconnectRealtime()

    let signOut: SignOut
    try {
      signOut = await authService.logout(silent)
    } finally {
      loading.value = false
      error.value = null
    }
    // A tab that asked the server before it had ended the session asks again.
    if (!silent && user.value === null) publishPrincipal(true)
    if ('unconfirmed' === signOut) await warnOfUnconfirmedSignOut()
  }

  /**
   * Mirror a session that was opened outside `login()` — the setup wizard
   * signs the new administrator in via cookies, then calls this so the rest
   * of the SPA (and the completion-screen navigation) see a signed-in user.
   */
  function adoptCurrentSession(): void {
    void syncFromAuthService()
  }

  async function refreshUser(): Promise<void> {
    loading.value = true
    let found: boolean
    try {
      found = Boolean(await authService.getCurrentUser())
      if (found) await syncFromAuthService()
    } catch (err) {
      console.error('Failed to refresh user:', err)
      found = false
    }
    // Session invalid. "Cannot tell" keeps whoever this page already is.
    if (!found && 'unreachable' !== authService.getSessionCheck().value) {
      user.value = null
      impersonator.value = null
    }
    loading.value = false
  }

  async function checkAuth(): Promise<void> {
    // Don't check auth multiple times
    if (initialized.value) return

    try {
      loading.value = true
      const currentUser = await authService.getCurrentUser()
      if (currentUser) {
        await syncFromAuthService()
        // Reload config to get user-specific data like plugins
        await useConfigStore().reload()
      }
    } catch {
      // Not authenticated or network error - that's fine, just stay logged out
      user.value = null
      impersonator.value = null
    } finally {
      loading.value = false
      initialized.value = true
      // Signal that auth check is complete
      if (authReadyResolve) {
        authReadyResolve()
        authReadyResolve = null
      }
    }
  }

  /**
   * Handle OAuth callback - user just returned from OAuth provider
   */
  async function handleOAuthCallback(): Promise<boolean> {
    loading.value = true
    error.value = null

    try {
      const result = await authService.handleOAuthCallback()

      if (result.success) {
        try {
          await resetUserScopedClientState()
        } catch (cleanupErr) {
          console.warn('User state cleanup failed during OAuth callback', cleanupErr)
        }
        await syncFromAuthService()
        initialized.value = true
        if (authReadyResolve) {
          authReadyResolve()
          authReadyResolve = null
        }
        // MOBILE-APP SEAM: link a signed-out store purchase to the freshly
        // authenticated account (no-op unless a redemption is pending).
        void redeemPendingIapPurchaseAfterAuth()
        return true
      } else {
        error.value = 'Login failed'
        return false
      }
    } catch {
      error.value = 'Login failed'
      return false
    } finally {
      loading.value = false
    }
  }

  /**
   * Revoke all sessions (logout everywhere)
   */
  async function revokeAllSessions(): Promise<{ success: boolean; sessionsRevoked?: number }> {
    loading.value = true

    try {
      const result = await authService.revokeAllSessions()
      if (result.success) {
        forgetDrafts()
        try {
          await resetUserScopedClientState()
        } catch (cleanupErr) {
          console.warn('User state cleanup failed during session revocation', cleanupErr)
        }
        user.value = null
        impersonator.value = null
        publishPrincipal(true)
      }
      return result
    } finally {
      loading.value = false
    }
  }

  function clearError(): void {
    error.value = null
    errorCode.value = null
  }

  /**
   * Start impersonating another user. Delegates to the backend, then refreshes
   * the auth state from /auth/me so all reactive consumers (banner, route
   * guards, sidebar) flip atomically. Returns a typed result so the caller
   * can show success / error notifications.
   */
  async function startImpersonation(userId: number): Promise<{ success: boolean; error?: string }> {
    const [{ impersonationApi }, { beginAuthMutation, endAuthMutation, refreshAccessToken }] =
      await Promise.all([
        import('@/services/api/impersonationApi'),
        import('@/services/api/httpClient'),
      ])

    // Guard the cookie-swap window (impersonate response -> /auth/me read)
    // against the automatic 401 -> /auth/refresh path. A refresh that fires
    // here still carries the admin's pre-swap cookies (the impersonation stash
    // is not set yet), so the backend mints a REGULAR admin token that clobbers
    // the impersonation cookie and /auth/me then reports no impersonator — the
    // banner never mounts. The lock makes any concurrent 401 wait for the swap
    // and retry with the new cookie instead of racing it.
    beginAuthMutation()
    try {
      // Let refreshes that started *before* the lock settle first, so our
      // impersonate response is guaranteed to be the last writer of the cookie.
      await settleInFlightRefreshes()

      // Mint a fresh admin access token as the guaranteed LAST writer before
      // the swap. impersonationApi.start() is a raw fetch with no 401-retry, so
      // without this it would fail outright if the admin's short-lived access
      // cookie had already expired and no refresh happened to be in flight.
      // Bypass the lock we hold — no competing refresh can run right now.
      // Best-effort: on failure the impersonate call surfaces the real error.
      await refreshAccessToken({ bypassMutationLock: true })

      const result = await impersonationApi.start(userId)
      if (!result.success) {
        return { success: false, error: result.error }
      }
      if (result.data) authService.adoptSwappedAccount(result.data.user, result.data.impersonator)

      // Drop any chat / message state the admin had loaded before we swap the
      // principal. The persisted `activeChatId` belongs to the admin and would
      // 404 against the impersonated user (#999). Doing this before
      // refreshUser() guarantees that whatever route re-renders next sees a
      // clean slate.
      try {
        await resetUserScopedClientState()
        await teardownRealtimeState()
      } catch (cleanupErr) {
        console.warn('User state cleanup failed during impersonation start', cleanupErr)
      }

      // Re-fetch /auth/me so user + impersonator + level + isAdmin all reflect
      // the post-swap session in one consistent step.
      await refreshUser()
    } finally {
      // Release before the non-critical follow-ups below: config reload and the
      // realtime resubscribe issue their own httpClient requests and must be
      // able to refresh normally again.
      endAuthMutation()
    }

    // Reload the config store, since plugin/feature visibility is user-scoped.
    try {
      await useConfigStore().reload()
    } catch (err) {
      // Non-fatal: the auth state is already correct, config will reload on
      // the next route navigation.
      console.warn('Config reload after impersonation start failed:', err)
    }

    // Re-open realtime for the now-impersonated principal.
    try {
      await resubscribeRealtimeState()
    } catch (realtimeErr) {
      console.warn('Realtime resubscribe after impersonation start failed:', realtimeErr)
    }

    return { success: true }
  }

  /**
   * Exit the active impersonation and restore the admin session. The
   * cookie-swap window matches `startImpersonation` (mutation lock, token
   * refresh, API, user-state reset, `/auth/me`). Config reload and realtime
   * resubscribe are fire-and-forget so the caller can `router.push('/admin')`
   * as soon as the session is restored — those follow-ups must not delay the
   * landing page past the banner hide (`refreshUser` clears `impersonator`).
   */
  async function stopImpersonation(): Promise<{ success: boolean; error?: string }> {
    const [{ impersonationApi }, { beginAuthMutation, endAuthMutation, refreshAccessToken }] =
      await Promise.all([
        import('@/services/api/impersonationApi'),
        import('@/services/api/httpClient'),
      ])

    // Symmetric to startImpersonation: while exiting, a concurrent refresh
    // still carrying the impersonation cookies (stash present) would be
    // impersonation-aware and re-mint an impersonation token, clobbering the
    // admin session the exit endpoint just restored. Guard the swap window.
    beginAuthMutation()
    try {
      await settleInFlightRefreshes()

      // Keep the session alive as the last writer before exiting: the exit call
      // is a raw fetch with no 401-retry, so a fresh (still impersonation-aware)
      // token guarantees it can authenticate even if the current access cookie
      // just expired. Bypass the lock we hold; best-effort.
      await refreshAccessToken({ bypassMutationLock: true })

      const result = await impersonationApi.stop()
      if (!result.success) {
        return { success: false, error: result.error }
      }
      if (result.data) authService.adoptSwappedAccount(result.data.user, null)

      // Symmetric to startImpersonation: the chat state currently in memory
      // belongs to the impersonated user and must not bleed back into the
      // admin's own session (#999).
      try {
        await resetUserScopedClientState()
        await teardownRealtimeState()
      } catch (cleanupErr) {
        console.warn('User state cleanup failed during impersonation stop', cleanupErr)
      }

      await refreshUser()
    } finally {
      endAuthMutation()
    }

    // Config reload + realtime resubscribe are user-scoped follow-ups, not
    // part of the session swap. Awaiting them here delayed onExit's
    // router.push('/admin') until after the banner already hid (refreshUser
    // clears impersonator). CI then waited 15s for view-admin on the chat
    // page and timed out. Kick them off without blocking the admin landing.
    void useConfigStore()
      .reload()
      .catch((err) => {
        console.warn('Config reload after impersonation stop failed:', err)
      })
    void resubscribeRealtimeState().catch((realtimeErr) => {
      console.warn('Realtime resubscribe after impersonation stop failed:', realtimeErr)
    })

    return { success: true }
  }

  // Reset store to initial state
  function $reset(): void {
    user.value = null
    impersonator.value = null
    loading.value = false
    error.value = null
    initialized.value = false
  }

  return {
    // State
    user,
    impersonator,
    loading,
    error,
    errorCode,
    initialized,
    // Computed
    isAuthenticated,
    userLevel,
    isPro,
    isAdmin,
    isImpersonating,
    canSeeAdminDiagnostics,
    // Actions
    login,
    register,
    logout,
    adoptCurrentSession,
    refreshUser,
    checkAuth,
    handleOAuthCallback,
    revokeAllSessions,
    startImpersonation,
    stopImpersonation,
    clearError,
    $reset,
  }
})
