<template>
  <div
    class="app-screen relative flex items-start justify-center bg-chat px-4 pb-10"
    style="padding-top: calc(env(safe-area-inset-top, 0px) + 5rem)"
  >
    <!-- The top padding clears these buttons, which sit below a notch as well. -->
    <AuthCornerToggles />
    <div class="w-full max-w-md my-auto surface-card rounded-2xl p-6 sm:p-8">
      <h1 class="text-xl font-semibold txt-primary mb-1">{{ heading }}</h1>
      <p v-if="unknownPlan && cards.length > 0" class="text-sm txt-secondary">
        {{ $t('auth.start.pickPlan') }}
      </p>

      <p v-if="cancelled" class="text-sm txt-primary mt-3" data-testid="start-cancelled">
        {{ $t('auth.start.cancelled') }}
      </p>

      <div v-if="cards.length > 0" class="mt-4" data-testid="start-plans">
        <PlanCards
          :plans="cards"
          :model-value="chosen ? chosen.id : null"
          :label="$t('auth.planCards.label')"
          @update:model-value="pick"
        />
        <p class="mt-2 text-xs txt-secondary">{{ $t('auth.planCards.everyPlan') }}</p>
      </div>

      <PayFirstEmailForm v-if="showForm" :plan="plan" class="mt-5" />

      <router-link
        v-else-if="settled && cards.length === 0"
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
 * The page of the hosted sales flow: pick a plan, give an email address,
 * go to the payment page. All on one page; a link may name the plan, which
 * is then picked already.
 *
 * A link may name a plan this install does not sell (an old `?plan=TEAM`),
 * a plan that is none, or no plan. The cards then wait for a pick. Each
 * card says what its plan includes, from the plans API. What is for sale is
 * what the plans API lists with a Stripe price; a plan only an app store
 * sells cannot be paid for here. Picking a card writes the plan into the
 * address, so a reload or a shared link keeps it. A visitor often comes from
 * the website, whose link names the language (`?lang=en`); the button in
 * the corner changes it.
 */
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import AuthCornerToggles from '@/components/auth/AuthCornerToggles.vue'
import PlanCards from '@/components/auth/PlanCards.vue'
import PayFirstEmailForm from '@/components/auth/PayFirstEmailForm.vue'
import { usePlanCards } from '@/composables/usePlanCards'
import { subscriptionApi, type SubscriptionPlan } from '@/services/api/subscriptionApi'
import { getConfigSync } from '@/services/api/httpClient'
import { isSellableLevel } from '@/utils/accountLevels'

const route = useRoute()
const router = useRouter()
const { t } = useI18n()
const { cardOf } = usePlanCards()

const plan = computed(() => String(route.query.plan || '').toUpperCase())
const cancelled = computed(() => route.query.cancelled === '1')

/** The plans this page can sell. Empty until the list is in, and when it does not come. */
const offered = ref<SubscriptionPlan[]>([])
/** True once the plan list has come: only then is a plan known not to be for sale. */
const listKnown = ref(false)
/** True once the request is over, with or without a list. */
const settled = ref(false)

const cards = computed(() => offered.value.map(cardOf))
// Name and price follow the plan in the address, which changes when a card is picked.
const chosen = computed(() => offered.value.find((entry) => entry.id === plan.value))
// A code a checkout may buy gets the form at once, and keeps it when the list
// does not come: the server decides at the payment step. The list takes the
// form away only by saying that the plan is not for sale.
const showForm = computed(
  () => isSellableLevel(plan.value) && (!listKnown.value || chosen.value !== undefined)
)
/** The address names a plan, and it is none this page sells. */
const unknownPlan = computed(() => plan.value !== '' && !showForm.value)
const heading = computed(() => {
  // The seat is named by its code until the plan list brings the name the server gives it.
  if (showForm.value) return t('auth.start.title', { plan: chosen.value?.name ?? plan.value })
  return t(unknownPlan.value ? 'auth.start.planInvalid' : 'auth.start.choosePlan')
})

function pick(id: string): void {
  void router.replace({ path: '/start', query: { ...route.query, plan: id, cancelled: undefined } })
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
</script>
