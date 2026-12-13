<template>
  <div class="app-screen flex items-start justify-center bg-chat px-4 py-10">
    <div class="w-full max-w-md my-auto surface-card rounded-2xl p-6 sm:p-8">
      <h1 class="text-xl font-semibold txt-primary mb-1">{{ heading }}</h1>
      <p v-if="showForm && chosen" class="text-sm txt-secondary mb-4">{{ priceOf(chosen) }}</p>

      <p v-if="cancelled" class="text-sm txt-primary mb-4" data-testid="start-cancelled">
        {{ $t('auth.start.cancelled') }}
      </p>

      <form v-if="showForm" class="flex flex-col gap-3" @submit.prevent="submit">
        <label class="text-sm font-medium txt-primary" for="start-email">
          {{ $t('auth.start.emailLabel') }}
        </label>
        <input
          id="start-email"
          v-model="email"
          type="email"
          required
          autocomplete="email"
          class="w-full px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:outline-none focus:ring-2 focus:ring-[var(--brand)]"
          data-testid="start-email"
        />
        <p class="text-xs txt-secondary">{{ $t('auth.start.emailHint') }}</p>

        <p
          v-if="message"
          class="text-sm text-red-600 dark:text-red-400"
          role="alert"
          data-testid="start-message"
        >
          {{ message }}
        </p>

        <button
          type="submit"
          class="btn-primary px-4 py-2.5 text-sm font-medium"
          :disabled="busy"
          data-testid="start-continue"
        >
          {{ $t('auth.start.continue') }}
        </button>
      </form>

      <div v-else-if="offered.length > 0" class="mt-3" data-testid="start-plans">
        <p v-if="plan" class="text-sm txt-secondary mb-3">{{ $t('auth.start.pickPlan') }}</p>
        <ul class="flex flex-col gap-2">
          <li v-for="entry in offered" :key="entry.id">
            <router-link
              :to="{ path: '/start', query: { plan: entry.id } }"
              class="btn-secondary px-4 py-2.5 text-sm font-medium flex items-center justify-between gap-3"
              data-testid="start-plan-link"
              :data-plan-id="entry.id"
            >
              <span class="font-semibold">{{ entry.name }}</span>
              <span>{{ priceOf(entry) }}</span>
            </router-link>
          </li>
        </ul>
      </div>

      <router-link
        v-else-if="settled"
        to="/register"
        class="btn-secondary px-4 py-2.5 text-sm font-medium inline-flex mt-3"
      >
        {{ $t('auth.register') }}
      </router-link>
    </div>
  </div>
</template>

<script setup lang="ts">
/**
 * The first page of the hosted sales flow: an email address for the plan of
 * the link, then the payment page.
 *
 * A link may name a plan this install does not sell (an old `?plan=TEAM`),
 * a plan that is none, or no plan. The page then lists the plans that are
 * for sale, each as a link back to this page with that plan in its address.
 * What is for sale is what the plans API lists with a Stripe price; a plan
 * only an app store sells cannot be paid for here.
 */
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { checkoutApi } from '@/services/api/checkoutApi'
import { subscriptionApi, type SubscriptionPlan } from '@/services/api/subscriptionApi'
import { ApiError } from '@/services/api/httpClient'
import { useSignupChallenge } from '@/composables/useSignupChallenge'
import { getConfigSync } from '@/services/api/httpClient'
import { isSellableLevel } from '@/utils/accountLevels'

const route = useRoute()
const router = useRouter()
const { t } = useI18n()
const { getToken } = useSignupChallenge()

const plan = computed(() => String(route.query.plan || '').toUpperCase())
const cancelled = computed(() => route.query.cancelled === '1')

/** The plans this page can sell. Empty until the list is in, and when it does not come. */
const offered = ref<SubscriptionPlan[]>([])
/** True once the plan list has come: only then is a plan known not to be for sale. */
const listKnown = ref(false)
/** True once the request is over, with or without a list. */
const settled = ref(false)

// Name and price follow the plan in the address, which changes while the page
// stays open when a link of the list below is followed.
const chosen = computed(() => offered.value.find((entry) => entry.id === plan.value))
// A code a checkout may buy gets the form at once, and keeps it when the list
// does not come: the server decides at the payment step. The list takes the
// form away only by saying that the plan is not for sale.
const showForm = computed(
  () => isSellableLevel(plan.value) && (!listKnown.value || chosen.value !== undefined)
)
const heading = computed(() => {
  // The seat is named by its code until the plan list brings the name the server gives it.
  if (showForm.value) return t('auth.start.title', { plan: chosen.value?.name ?? plan.value })
  return t(plan.value ? 'auth.start.planInvalid' : 'auth.start.choosePlan')
})

const email = ref('')
const busy = ref(false)
const message = ref('')

function priceOf(entry: SubscriptionPlan): string {
  return `${entry.price} ${entry.currency} ${t('auth.start.perMonth')}`
}

if (getConfigSync().auth?.payFirst !== true) {
  void router.replace('/register')
}

// The plan list is asked for once, when the page opens, whatever the address names.
subscriptionApi
  .getPlans()
  .then((catalogue) => {
    offered.value = catalogue.plans.filter((entry) => Boolean(entry.stripePriceId))
    listKnown.value = true
  })
  .catch(() => undefined)
  .finally(() => {
    settled.value = true
  })

const MESSAGE_FOR_CODE: Record<string, string> = {
  PAY_FIRST_EMAIL_INVALID: 'auth.start.emailInvalid',
  PAY_FIRST_PLAN_INVALID: 'auth.start.planInvalid',
  PAY_FIRST_RATE_LIMITED: 'auth.start.busy',
  PAY_FIRST_UNAVAILABLE: 'auth.start.unavailable',
  SIGNUP_PAUSED: 'auth.start.paused',
  SIGNUP_CHALLENGE_FAILED: 'auth.start.unavailable',
}

async function submit() {
  if (busy.value) return
  busy.value = true
  message.value = ''
  try {
    const challengeToken = await getToken('checkout_start')
    const started = await checkoutApi.start(email.value.trim(), plan.value, challengeToken)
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
</script>
