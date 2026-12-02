import { computed, onMounted, onUnmounted, ref, watch, type Ref } from 'vue'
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

/** The page's own path; a change of anything else is another page. */
const CONNECT_ROUTE = '/connect/desktop'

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

/** Run `task` unless it is already running; `busy` says whether it is. */
async function once(busy: Ref<boolean>, task: () => Promise<void>): Promise<void> {
  if (busy.value) return
  busy.value = true
  try {
    await task()
  } finally {
    busy.value = false
  }
}

/** What the page shows, and the one way it turns into an error. */
function usePageState() {
  const viewState = ref<DesktopConnectState>('loading')
  const errorKey = ref<DesktopConnectError>('errorInvalid')
  const canRetry = ref(false)

  function fail(key: DesktopConnectError, retry: boolean): void {
    errorKey.value = key
    canRetry.value = retry
    viewState.value = 'error'
  }

  return { viewState, errorKey, canRetry, fail }
}

/**
 * What /connect/desktop does: read the app's request, find out whether the
 * signed-in account may connect a computer, and on the person's click carry a
 * one-time pairing code back to the app.
 */
export function useDesktopConnect() {
  const route = useRoute()
  const account = useConnectAccount()

  const page = usePageState()
  const { viewState, fail } = page
  const checking = ref(false)
  let handoverTimer: ReturnType<typeof setTimeout> | undefined
  /**
   * Counts the requests this page has shown. Work started for an earlier
   * request, or before the person left, sees another number and stops, so a
   * late code never sends the browser to a port the page no longer shows.
   */
  let round = 0

  const request = computed(() => parseDesktopConnectRequest(route.query))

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

  /** Start over for the request the address bar shows now. */
  async function evaluate(): Promise<void> {
    const mine = ++round
    clearTimeout(handoverTimer)
    viewState.value = 'loading'
    const problem = requestProblem(request.value)
    if (problem) {
      fail(problem, false)
      return
    }
    await authReady
    if (mine === round) settle()
  }

  function checkAgain(): Promise<void> {
    const mine = round
    return once(checking, async () => {
      await account.refresh()
      if (mine === round) settle()
    })
  }

  async function connect(): Promise<void> {
    const target = request.value
    const mine = round
    if (!target) {
      fail('errorInvalid', false)
      return
    }
    viewState.value = 'busy'
    try {
      const { code } = await desktopApi.createPairingCode()
      if (mine !== round) return
      handoverTimer = setTimeout(() => fail('errorNoAnswer', true), HANDOVER_GRACE_MS)
      window.location.assign(desktopCallbackUrl(target, code))
    } catch (err) {
      if (mine === round) fail(...codeFailure(err))
    }
  }

  // Another account in another tab, or none: a code asked for the account
  // before must not connect the app, so the person presses the button again.
  watch(account.identity, () => {
    if (viewState.value === 'loading' || viewState.value === 'error') return
    round++
    clearTimeout(handoverTimer)
    settle()
  })
  // The same account gained a plan or a confirmed address, or lost one.
  watch(account.blocker, () => {
    if (['signedOut', 'blocked', 'ready'].includes(viewState.value)) settle()
  })
  // Back, Forward, or the app asking again change only the query: same page,
  // another request.
  watch(
    () => route.fullPath,
    () => {
      if (route.path === CONNECT_ROUTE) void evaluate()
    }
  )
  // A plan bought or an address confirmed in another tab shows up on return.
  onTabReturn(() => {
    if (viewState.value === 'blocked') void checkAgain()
  })
  onMounted(() => void evaluate())
  onUnmounted(() => {
    round++
    clearTimeout(handoverTimer)
  })

  return { ...account, ...page, checking, request, evaluate, checkAgain, connect }
}
