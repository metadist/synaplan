import { computed, onMounted, onUnmounted, ref, watch, type Ref } from 'vue'
import { useRoute } from 'vue-router'
import { authReady } from '@/stores/auth'
import { ApiError } from '@/services/api/httpClient'
import { codingClientApi, type CodingLoginStatus } from '@/services/api/codingClientApi'
import { forgetDesktopConnect } from '@/desktop-connect/resume'
import { useConnectAccount } from '@/desktop-connect/useConnectAccount'

export type CodingConnectState =
  | 'loading'
  | 'signedOut'
  | 'blocked'
  | 'ready'
  | 'approved'
  | 'connected'
  | 'denied'
  | 'expired'
  | 'error'

export type CodingConnectError = 'errorLoad' | 'errorKeyLimit' | 'errorImpersonation'

/** What to tell the person about where the terminal is; null when it is right here. */
export type NetworkNotice = 'otherNetwork' | 'unknownNetwork' | null

/** How often the page asks whether the terminal collected its key. */
export const COLLECT_POLL_MS = 1500

const CODE = /^[2-9A-HJKMNP-TV-Z]{12}$/

/** The login as the server sees it; `waiting` is the person's turn. */
function stateOf(status: CodingLoginStatus): CodingConnectState {
  return status === 'waiting' ? 'ready' : status
}

function networkNoticeOf(sameNetwork: boolean | null): NetworkNotice {
  if (sameNetwork === true) return null
  return sameNetwork === false ? 'otherNetwork' : 'unknownNetwork'
}

const ERRORS: Record<string, CodingConnectError> = {
  api_key_limit: 'errorKeyLimit',
  impersonation: 'errorImpersonation',
}

/** The refusals that mean the page is out of date: decided meanwhile, gone, or the terminal moved. */
const OUTDATED = ['unknown_code', 'network_changed']

function codeOf(err: unknown): string {
  return err instanceof ApiError ? (err.code ?? '') : ''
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
 * Where the login with this code stands on the server. Follows it by itself
 * while the terminal still has to collect its key.
 */
function useLoginState(code: Ref<string>) {
  const viewState = ref<CodingConnectState>('loading')
  const errorKey = ref<CodingConnectError>('errorLoad')
  const sameNetwork = ref<boolean | null>(null)
  const networkNotice = computed(() => networkNoticeOf(sameNetwork.value))
  let timer: ReturnType<typeof setTimeout> | undefined
  /** Work started for an earlier code, or before the person left, sees another number and stops. */
  let round = 0

  function restart(): number {
    clearTimeout(timer)
    viewState.value = 'loading'
    return ++round
  }

  function fail(err: unknown): void {
    errorKey.value = ERRORS[codeOf(err)] ?? 'errorLoad'
    viewState.value = 'error'
  }

  async function load(mine: number): Promise<void> {
    try {
      const login = await codingClientApi.login(code.value)
      if (mine !== round) return
      sameNetwork.value = login.sameNetwork
      viewState.value = stateOf(login.status)
      if (login.status === 'approved') {
        timer = setTimeout(() => void load(mine), COLLECT_POLL_MS)
      }
    } catch (err) {
      if (mine === round) fail(err)
    }
  }

  async function decide(approve: boolean): Promise<void> {
    const mine = round
    try {
      await codingClientApi.decideLogin(code.value, approve, sameNetwork.value)
      if (mine === round) await load(mine)
    } catch (err) {
      if (mine !== round) return
      // Nothing was decided: show how the login stands, and the person decides again.
      if (OUTDATED.includes(codeOf(err))) await load(mine)
      else fail(err)
    }
  }

  onUnmounted(() => {
    round++
    clearTimeout(timer)
  })

  return {
    viewState,
    errorKey,
    networkNotice,
    restart,
    load,
    decide,
    isCurrent: (mine: number) => mine === round,
  }
}

/**
 * What /connect/coding does: find out which terminal asks, whether the
 * signed-in account may connect it, carry the decision to the server, and
 * wait until the terminal has its key.
 */
export function useCodingConnect() {
  const route = useRoute()
  const account = useConnectAccount()
  const code = computed(() => String(route.query.code ?? '').toUpperCase())
  const login = useLoginState(code)
  const { viewState, errorKey, networkNotice } = login
  const busy = ref(false)

  async function once(task: () => Promise<void>): Promise<void> {
    if (busy.value) return
    busy.value = true
    try {
      await task()
    } finally {
      busy.value = false
    }
  }

  async function evaluate(): Promise<void> {
    const mine = login.restart()
    await authReady
    if (!login.isCurrent(mine)) return
    if (!CODE.test(code.value)) {
      viewState.value = 'expired'
      return
    }
    if (!account.signedIn.value) {
      viewState.value = 'signedOut'
      return
    }
    // Back on this page with a session: the note for another tab is done.
    forgetDesktopConnect()
    if (account.blocker.value) viewState.value = 'blocked'
    else await login.load(mine)
  }

  const decide = (approve: boolean): Promise<void> =>
    once(async () => {
      await login.decide(approve)
      if (viewState.value !== 'error') return
      // The plan may have ended since this page opened: then say that instead.
      await account.refresh()
      if (viewState.value === 'error' && account.blocker.value) viewState.value = 'blocked'
    })

  const checkAgain = (): Promise<void> =>
    once(async () => {
      await account.refresh()
      if (!account.blocker.value) await evaluate()
    })

  // Another account in another tab, or none: the person decides again.
  watch(account.identity, () => void evaluate())
  watch(code, () => void evaluate())
  // A plan bought or an address confirmed in another tab shows up on return.
  onTabReturn(() => {
    if (viewState.value === 'blocked') void checkAgain()
  })
  onMounted(() => void evaluate())

  return {
    ...account,
    viewState,
    errorKey,
    networkNotice,
    busy,
    code,
    evaluate,
    decide,
    checkAgain,
  }
}
