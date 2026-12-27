<template>
  <div
    v-if="visible"
    class="space-y-6"
    data-testid="section-billing-reload"
    :aria-busy="reload.loading.value"
  >
    <p
      v-if="reload.loading.value"
      class="surface-card rounded-lg p-6 text-sm txt-secondary"
      data-testid="state-billing-loading"
    >
      {{ $t('billing.loading') }}
    </p>

    <div
      v-else-if="reload.loadFailed.value"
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

    <template v-else-if="settings && budget && settings.replaces_topup">
      <BillingBudgetCard :budget="budget" :level="level">
        <BillingOpenReload
          v-if="settings.state !== 'none'"
          class="mt-5"
          :state="settings.state"
          :amount="settings.reload_amount_eur"
          :hosted-url="settings.hosted_invoice_url"
          :busy="reload.busy.value"
          @retry="reload.retry"
          @cancel="reload.cancel"
        />

        <!-- An account an app store or a partner bills is never charged here. -->
        <p
          v-else-if="settings.payer === 'other'"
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
              :class="{ 'animate-spin': reload.busy.value }"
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
        v-if="settings.payer !== 'other'"
        :settings="settings"
        :card="reload.card.value"
        :card-label="reload.cardLabel.value"
        :busy="reload.busy.value"
        @set-auto="reload.setAuto"
        @save-amount="reload.saveAmount"
        @portal="reload.openPortal"
      />

      <BillingReloadHistory
        v-if="settings.payer !== 'other' || reload.history.value.length > 0"
        :rows="reload.history.value"
        :busy="reload.busy.value"
        @open-invoice="reload.openInvoice"
      />
    </template>
  </div>
</template>

<script setup lang="ts">
/**
 * The budget and its reloads on Settings → Billing, for an account on a
 * seat: what is left, a reload by hand, the automatic reload, and the
 * reloads so far with their invoices.
 *
 * Shown where a reload exists: on an install with billing, outside the
 * mobile app (a store sells there, and the server refuses every charge
 * from the app), and for an account the server says reloads
 * (`replaces_topup`). Every other account sees the billing address alone.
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
import { formatEuros } from '@/utils/formatPrice'

const config = useConfigStore()
const auth = useAuthStore()
const reload = useBillingReload()

const visible = computed(() => config.billing.enabled && !isNativeApp())
const settings = computed(() => reload.settings.value)
const budget = computed(() => reload.budget.value)
const level = computed(() => auth.user?.level)
const amountShown = computed(() => formatEuros(settings.value?.amount_eur ?? 0, true))

onMounted(() => {
  if (visible.value) void reload.load()
})
</script>
