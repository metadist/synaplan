<template>
  <div
    v-if="shows"
    class="space-y-6"
    data-testid="section-billing-reload"
    :aria-busy="reload.loading.value"
  >
    <p
      v-if="shows === 'loading'"
      class="surface-card rounded-lg p-6 text-sm txt-secondary"
      data-testid="state-billing-loading"
    >
      {{ $t('billing.loading') }}
    </p>

    <div
      v-else-if="shows === 'failed'"
      class="surface-card rounded-lg p-6"
      role="alert"
      data-testid="state-billing-load-failed"
    >
      <p class="text-sm txt-primary">{{ $t('billing.loadFailed') }}</p>
      <button
        type="button"
        class="btn-primary mt-4 px-4 py-2.5 text-sm font-medium"
        data-testid="btn-billing-retry"
        @click="reload.load"
      >
        {{ $t('common.retry') }}
      </button>
    </div>

    <template v-else-if="settings && budget">
      <!-- A read after a charge failed: the figures below are the ones from before. -->
      <div
        v-if="reload.stale.value"
        class="alert-info rounded-xl p-4 flex flex-wrap items-center justify-between gap-3"
        role="status"
        data-testid="state-billing-stale"
      >
        <p class="text-sm alert-info-text">{{ $t('billing.refreshFailed') }}</p>
        <button
          type="button"
          class="btn-secondary px-4 py-2.5 text-sm font-medium disabled:opacity-50 disabled:cursor-not-allowed"
          :disabled="reload.busy.value"
          data-testid="btn-billing-refresh"
          @click="reload.load"
        >
          {{ $t('common.retry') }}
        </button>
      </div>

      <BillingBudgetCard :budget="budget" :level="level" :renews="settings.plan_renews">
        <BillingOpenReload
          v-if="settings.state !== 'none'"
          class="mt-5"
          :state="settings.state"
          :amount="settings.reload_amount_eur"
          :hosted-url="settings.hosted_invoice_url"
          :busy="reload.busy.value"
          :charging="reload.charging.value"
          @retry="reload.retry"
          @cancel="reload.cancel"
        />

        <!-- An account an app store or a partner bills is never charged here. -->
        <p
          v-else-if="billedElsewhere"
          class="mt-5 text-sm txt-secondary"
          data-testid="text-reload-other-payer"
        >
          {{ $t('billing.errors.otherPayer') }}
        </p>

        <div v-else-if="settings.amount_eur !== null" class="mt-5">
          <button
            type="button"
            class="btn-primary px-4 py-2.5 text-sm font-medium inline-flex items-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed"
            :disabled="reload.busy.value"
            data-testid="btn-reload-now"
            @click="reload.reloadNow"
          >
            <ArrowPathIcon
              class="w-5 h-5"
              :class="{ 'animate-spin': reload.charging.value }"
              aria-hidden="true"
            />
            {{ $t('billing.reloadNow.button', { amount: amountShown }) }}
          </button>
          <p class="mt-2 text-sm txt-secondary" data-testid="text-reload-now-hint">
            {{ $t('billing.reloadNow.hint', { amount: amountShown }) }}
          </p>
        </div>

        <p
          v-if="reload.error.value"
          class="mt-3 text-sm text-red-600 dark:text-red-400"
          role="alert"
          data-testid="error-billing-reload"
        >
          {{ reload.error.value }}
        </p>
        <!-- The provider needs a billing address before it can invoice: the portal takes it. -->
        <button
          v-if="reload.needsAddress.value"
          type="button"
          class="btn-secondary mt-3 px-4 py-2.5 text-sm font-medium disabled:opacity-50 disabled:cursor-not-allowed"
          :disabled="reload.busy.value"
          data-testid="btn-billing-add-address"
          @click="reload.openPortal"
        >
          {{ $t('limitReached.reload.addAddress') }}
        </button>
      </BillingBudgetCard>

      <BillingAutoReloadCard
        v-if="!billedElsewhere"
        :settings="settings"
        :card="reload.card.value"
        :card-label="reload.cardLabel.value"
        :busy="reload.busy.value"
        @set-auto="reload.setAuto"
        @save="reload.saveNumbers"
        @portal="reload.openPortal"
      />

      <BillingReloadHistory
        v-if="!billedElsewhere || reload.history.value.length > 0"
        :rows="reload.history.value"
        :busy="reload.busy.value"
        @open-invoice="reload.openInvoice"
      />
    </template>
  </div>
</template>

<script setup lang="ts">
/**
 * The budget and its reloads, for an account on a seat: what is left, a
 * reload by hand, the automated reload, and the reloads so far with their
 * invoices. It is the top of the usage page, where a person looks for
 * their budget, and of Settings → Billing, where the mails and the limit
 * dialog lead.
 *
 * Shown on an install with billing, outside the mobile app (a store sells
 * there, and the server refuses every charge from the app), to an account
 * the server says has a seat budget (`seat_budget`). Every other account
 * sees nothing of it.
 *
 * A seat that an app store or a partner bills has the same budget and is
 * never charged here: it sees the budget and one sentence that says so,
 * and neither the reload button nor the automated reload.
 */
import { computed, onMounted } from 'vue'
import { ArrowPathIcon } from '@heroicons/vue/24/outline'
import BillingAutoReloadCard from '@/components/billing/BillingAutoReloadCard.vue'
import BillingBudgetCard from '@/components/billing/BillingBudgetCard.vue'
import BillingOpenReload from '@/components/billing/BillingOpenReload.vue'
import BillingReloadHistory from '@/components/billing/BillingReloadHistory.vue'
import { useBillingReload } from '@/composables/useBillingReload'
import { isNativeApp } from '@/services/api/nativeRuntime'
import { useAuthStore } from '@/stores/auth'
import { useConfigStore } from '@/stores/config'
import { isPaidLevel } from '@/utils/accountLevels'
import { formatEuros } from '@/utils/formatPrice'

const config = useConfigStore()
const auth = useAuthStore()
const reload = useBillingReload()

const visible = computed(() => config.billing.enabled && !isNativeApp())
const settings = computed(() => reload.settings.value)
const budget = computed(() => reload.budget.value)
const level = computed(() => auth.user?.level)
/**
 * What the panel has to show, or nothing at all: the page around it then
 * keeps no empty box. Only a paid level can have a budget, so a free
 * account is told nothing about one while the answer is on its way, or
 * when it did not come.
 */
const shows = computed<'loading' | 'failed' | 'budget' | null>(() => {
  if (!visible.value) return null
  const expectsBudget = isPaidLevel(level.value)
  if (reload.loading.value) return expectsBudget ? 'loading' : null
  if (reload.loadFailed.value) return expectsBudget ? 'failed' : null
  return settings.value?.seat_budget && budget.value ? 'budget' : null
})
/**
 * Somebody else bills the account. The server names an app store as the
 * payer. A partner's customer has no payer of their own: there the server
 * offers no reload although an amount is set.
 */
const billedElsewhere = computed(() => {
  const loaded = settings.value
  if (!loaded) return false
  return loaded.payer === 'other' || (!loaded.replaces_topup && loaded.amount_eur !== null)
})
const amountShown = computed(() => formatEuros(settings.value?.amount_eur ?? 0, true))

onMounted(() => {
  if (visible.value) void reload.load()
})
</script>
