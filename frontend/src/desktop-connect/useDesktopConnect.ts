import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { authReady } from '@/stores/auth'
import { isDesktopAgentEnabled } from '@/composables/useDesktopAgentFeature'
import { ApiError } from '@/services/api/httpClient'
import { desktopApi } from '@/services/api/desktopApi'
import {
  desktopCallbackUrl,
  parseDesktopConnectRequest,
  type DesktopConnectRequest,
} from './handoff'
import { forgetDesktopConnect } from './resume'
import { useConnectAccount } from './useConnectAccount'

export type DesktopConnectState = 'loading' | 'signedOut' | 'blocked' | 'ready' | 'busy' | 'error'

export type DesktopConnectError =
  'errorInvalid' | 'errorDisabled' | 'errorCode' | 'errorTooMany' | 'errorNoAnswer'

/**
 * The browser shows its own error page when the app is no longer waiting.
 * This covers a hand-over that never starts, for example one an extension
 * stopped.
 */
export const HANDOVER_GRACE_MS = 6000

/** A code could not be made: which message, and whether trying again helps. */
function codeFailure(err: unknown): [DesktopConnectError, boolean] {
  const status = err instanceof ApiError ? err.status : 0
  if (status === 404) return ['errorDisabled', false]
  return [status === 429 ? 'errorTooMany' : 'errorCode', true]
}

/** Why the page cannot serve this request at all, whoever is signed in. */
function requestProblem(request: DesktopConnectRequest | null): DesktopConnectError | null {
  if (!request) return 'errorInvalid'
  return isDesktopAgentEnabled() ? null : 'errorDisabled'
}

/** Run `onReturn` each time the person comes back to this tab. */
function onTabReturn(onReturn: () => void): void {
  const listener = (): void => {
    if (document.visibilityState === 'visible') onReturn()
  }
  onMounted(() => document.addEventListener('visibilitychange', listener))
  onUnmounted(() => document.removeEventListener('visibilitychange', listener))
}

/**
 * What /connect/desktop does: read the app's request, find out whether the
 * signed-in account may connect a computer, and on the person's click carry a
 * one-time pairing code back to the app.
 */
export function useDesktopConnect() {
  const route = useRoute()
  const account = useConnectAccount()

  const viewState = ref<DesktopConnectState>('loading')
  const errorKey = ref<DesktopConnectError>('errorInvalid')
  const canRetry = ref(false)
  const checking = ref(false)
  let handoverTimer: ReturnType<typeof setTimeout> | undefined
  /** False once the person left the page; a code that arrives later goes nowhere. */
  let onPage = true

  const request = computed(() => parseDesktopConnectRequest(route.query))

  function fail(key: DesktopConnectError, retry: boolean): void {
    errorKey.value = key
    canRetry.value = retry
    viewState.value = 'error'
  }

  /** Where the page stands for the current session. */
  function settle(): void {
    if (!account.signedIn.value) {
      viewState.value = 'signedOut'
      return
    }
    // Back on this page with a session: the note for another tab is done.
    forgetDesktopConnect()
    viewState.value = account.blocker.value ? 'blocked' : 'ready'
  }

  async function evaluate(): Promise<void> {
    viewState.value = 'loading'
    const problem = requestProblem(request.value)
    if (problem) {
      fail(problem, false)
      return
    }
    await authReady
    settle()
  }

  async function checkAgain(): Promise<void> {
    if (checking.value) return
    checking.value = true
    try {
      await account.refresh()
      settle()
    } finally {
      checking.value = false
    }
  }

  async function connect(): Promise<void> {
    const target = request.value
    if (!target) {
      fail('errorInvalid', false)
      return
    }
    viewState.value = 'busy'
    try {
      const { code } = await desktopApi.createPairingCode()
      if (!onPage) return
      handoverTimer = setTimeout(() => fail('errorNoAnswer', true), HANDOVER_GRACE_MS)
      window.location.assign(desktopCallbackUrl(target, code))
    } catch (err) {
      if (onPage) fail(...codeFailure(err))
    }
  }

  // Signing in or out in another tab changes what this page may offer.
  watch([account.signedIn, account.blocker], () => {
    if (['signedOut', 'blocked', 'ready'].includes(viewState.value)) settle()
  })

  // A plan bought or an address confirmed in another tab shows up on return.
  onTabReturn(() => {
    if (viewState.value === 'blocked') void checkAgain()
  })
  onMounted(() => void evaluate())
  onUnmounted(() => {
    onPage = false
    clearTimeout(handoverTimer)
  })

  return {
    ...account,
    viewState,
    errorKey,
    canRetry,
    checking,
    request,
    evaluate,
    checkAgain,
    connect,
  }
}
