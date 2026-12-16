<template>
  <div class="app-screen flex items-start justify-center bg-chat px-4 py-10">
    <div
      class="w-full max-w-md my-auto surface-card rounded-2xl p-6 sm:p-8"
      data-testid="welcome-card"
    >
      <div class="flex items-start gap-3">
        <Icon
          v-if="state === 'working'"
          icon="mdi:loading"
          class="w-5 h-5 mt-0.5 flex-shrink-0 animate-spin text-brand"
          aria-hidden="true"
        />
        <Icon
          v-else-if="state === 'ready'"
          icon="heroicons:check-circle"
          class="w-5 h-5 mt-0.5 flex-shrink-0 text-brand"
          aria-hidden="true"
        />
        <div role="status" aria-live="polite">
          <p class="text-sm txt-primary" data-testid="welcome-status">{{ sentence }}</p>
          <p
            v-if="state === 'ready'"
            class="text-sm txt-secondary mt-1"
            data-testid="welcome-continuing"
          >
            {{ $t('auth.welcome.continuing') }}
          </p>
        </div>
      </div>

      <router-link
        v-if="state === 'ready'"
        to="/"
        replace
        class="btn-primary px-4 py-2.5 text-sm font-medium inline-flex mt-4"
        data-testid="welcome-to-chat"
      >
        {{ $t('auth.welcome.toChat') }}
      </router-link>
      <button
        v-else-if="state === 'unconfirmed' || state === 'unreachable'"
        type="button"
        class="btn-secondary px-4 py-2.5 text-sm font-medium mt-4"
        data-testid="welcome-retry"
        @click="settle"
      >
        {{ $t('auth.welcome.retry') }}
      </button>
      <router-link
        v-else-if="state === 'existing' || state === 'other'"
        to="/login"
        class="btn-secondary px-4 py-2.5 text-sm font-medium inline-flex mt-4"
      >
        {{ $t('auth.login') }}
      </router-link>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Icon } from '@iconify/vue'
import { checkoutApi, type CheckoutClaim } from '@/services/api/checkoutApi'
import { subscriptionApi } from '@/services/api/subscriptionApi'
import { ApiError } from '@/services/api/httpClient'
import { authService } from '@/services/authService'
import { useAuthStore } from '@/stores/auth'
import { useConfigStore } from '@/stores/config'

const ATTEMPTS = 6
const PAUSE_MS = 2000
/** How long "your plan is active" stays up before the chat opens by itself. */
const CONTINUE_MS = 1500

type WelcomeState =
  | 'working'
  | 'ready'
  | 'existing'
  | 'conflict'
  | 'unconfirmed'
  | 'unreachable'
  | 'other'
  | 'missing'

const route = useRoute()
const router = useRouter()
const { t } = useI18n()

const state = ref<WelcomeState>('working')
const plan = ref('')
const email = ref('')
/** The name of each plan that is sold, by its code. */
const planNames = ref<Record<string, string>>({})
let stopped = false
let continueTimer: ReturnType<typeof setTimeout> | undefined

const sentence = computed(() => {
  const values = { plan: planName(plan.value), email: email.value }
  const key = {
    working: 'auth.welcome.working',
    ready: 'auth.welcome.ready',
    existing: 'auth.welcome.existing',
    conflict: 'auth.welcome.conflict',
    unconfirmed: 'auth.welcome.unconfirmed',
    unreachable: 'auth.welcome.unreachable',
    other: 'auth.welcome.otherBrowser',
    missing: 'auth.welcome.notFound',
  }[state.value]
  return t(key, values)
})

onMounted(settle)
onMounted(loadPlanNames)
onUnmounted(() => {
  stopped = true
  clearTimeout(continueTimer)
})

async function settle() {
  const sessionId = String(route.query.session_id || '')
  if ('' === sessionId) {
    state.value = 'missing'
    return
  }
  state.value = 'working'
  let unconfirmed = false
  for (let attempt = 0; attempt < ATTEMPTS && !stopped; attempt++) {
    try {
      const claim = await checkoutApi.claim(sessionId)
      if (stopped) return
      plan.value = claim.plan
      email.value = claim.email
      if (claim.status === 'pending') {
        unconfirmed = true
        await pause()
        continue
      }
      const arrived = await arrive(claim)
      if (stopped) return
      state.value = arrived
      if (arrived === 'ready') continueToChat()
      return
    } catch (err) {
      if (err instanceof ApiError && err.status === 404) {
        state.value = 'missing'
        return
      }
      await pause()
    }
  }
  if (!stopped) state.value = unconfirmed ? 'unconfirmed' : 'unreachable'
}

/**
 * Where a confirmed payment leaves this browser. The server signs in only the
 * browser that paid, and only once. Someone who reopens this page, or who
 * paid with the address they are already signed in with, goes on as well.
 */
async function arrive(claim: CheckoutClaim): Promise<WelcomeState> {
  if (claim.status === 'ready' && claim.signedIn) {
    return (await adoptSession()) ? 'ready' : 'other'
  }
  if (claim.status === 'ready' || claim.status === 'existing') {
    if (await signedInAs(claim.email)) return 'ready'
    return claim.status === 'ready' ? 'other' : 'existing'
  }
  return claim.status === 'conflict' ? 'conflict' : 'unreachable'
}

/**
 * The claim has just set the session cookies. A buyer's browser has never
 * been signed in, so it holds no session hint, and the app's usual check
 * would not even ask who is signed in. The step a social sign-in uses asks
 * the server regardless and replaces whatever account the browser showed
 * before.
 */
async function adoptSession(): Promise<boolean> {
  if (!(await useAuthStore().handleOAuthCallback())) return false
  await useConfigStore().reload()
  return true
}

/**
 * True when this browser is already signed in to the account of this
 * address. Asked even without a session hint: a buyer whose first visit
 * here left none still holds the cookies of the new account.
 */
async function signedInAs(address: string): Promise<boolean> {
  const me = await askWhoIsSignedIn()
  if (!me || me.email.toLowerCase() !== address.toLowerCase()) return false
  await useAuthStore().refreshUser()
  await useConfigStore().reload()
  return true
}

/**
 * The signed-in account, asked of the server whether or not the browser holds
 * a session hint. A retry count above zero makes getCurrentUser ask without
 * one, but it gives up after a 401 before refreshing; an expired access token
 * is therefore renewed here with the refresh cookie, and the server asked
 * again.
 */
async function askWhoIsSignedIn() {
  const me = await authService.getCurrentUser(1, 0)
  if (me || !(await authService.refreshToken())) return me
  return authService.getCurrentUser(1, 0)
}

/** The chat opens by itself; the button is there for anyone quicker. */
function continueToChat(): void {
  continueTimer = setTimeout(() => {
    if (!stopped) void router.replace('/')
  }, CONTINUE_MS)
}

/** The page works without the names: a plan is then called by its code. */
function loadPlanNames(): void {
  subscriptionApi
    .getPlans()
    .then((catalogue) => {
      planNames.value = Object.fromEntries(catalogue.plans.map((entry) => [entry.id, entry.name]))
    })
    .catch(() => undefined)
}

function pause(): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, PAUSE_MS))
}

/** The plan as the server names it. Its code until the plan list is in, and for a plan no longer listed. */
function planName(id: string): string {
  return planNames.value[id] ?? id
}
</script>
