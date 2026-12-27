<template>
  <div
    class="rounded-xl p-4"
    :class="state === 'failed' ? 'alert-error' : 'alert-info'"
    :role="state === 'failed' ? 'alert' : 'status'"
    data-testid="section-open-reload"
    :data-state="state"
  >
    <p
      class="text-sm font-medium"
      :class="state === 'failed' ? 'alert-error-text' : 'alert-info-text'"
    >
      {{ $t(`billing.open.${state}`, { amount: shownAmount }) }}
    </p>

    <div class="mt-3 flex flex-wrap gap-2">
      <!-- The invoice page: the way to pay when no card is saved, or the bank asks. -->
      <a
        v-if="hostedUrl"
        :href="hostedUrl"
        target="_blank"
        rel="noopener noreferrer"
        class="px-4 py-2.5 text-sm font-medium inline-flex items-center gap-2"
        :class="state === 'action_required' ? 'btn-primary' : 'btn-secondary'"
        data-testid="link-open-reload-invoice"
      >
        <ArrowTopRightOnSquareIcon class="w-5 h-5" aria-hidden="true" />
        {{ $t('limitReached.reload.openInvoice') }}
      </a>
      <button
        type="button"
        class="px-4 py-2.5 text-sm font-medium inline-flex items-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed"
        :class="state === 'failed' ? 'btn-primary' : 'btn-secondary'"
        :disabled="busy"
        data-testid="btn-open-reload-retry"
        @click="emit('retry')"
      >
        <ArrowPathIcon class="w-5 h-5" :class="{ 'animate-spin': charging }" aria-hidden="true" />
        {{ retryLabel }}
      </button>
      <!-- A payment that is still settling cannot be ended: the money may be on its way. -->
      <button
        v-if="state !== 'pending'"
        type="button"
        class="btn-secondary px-4 py-2.5 text-sm font-medium inline-flex items-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed"
        :disabled="busy"
        data-testid="btn-open-reload-end"
        @click="emit('cancel')"
      >
        <XMarkIcon class="w-5 h-5" aria-hidden="true" />
        {{ $t('billing.open.end') }}
      </button>
    </div>
  </div>
</template>

<script setup lang="ts">
/**
 * The reload that is open and was not paid: a declined card, an invoice
 * that waits for the person, or a payment that is still settling. It says
 * which, and offers what the person can do: try the card again, pay on the
 * page of the invoice, or end the reload so that nothing is charged.
 *
 * While a reload is open no other one starts, by hand or by itself. That
 * is why the billing page shows this above everything else about reloads.
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowPathIcon, ArrowTopRightOnSquareIcon, XMarkIcon } from '@heroicons/vue/24/outline'
import { formatEuros } from '@/utils/formatPrice'

const props = defineProps<{
  state: 'pending' | 'failed' | 'action_required'
  /** The whole euros the open reload charges. */
  amount: number | null
  hostedUrl: string | null
  busy: boolean
  /** The call that runs is the one this button started. */
  charging: boolean
}>()

const emit = defineEmits<{
  /** Ask how the reload stands, and charge it once more while it is open. */
  retry: []
  /** End the reload: take its invoice back. */
  cancel: []
}>()

const { t } = useI18n()

const shownAmount = computed(() => formatEuros(props.amount ?? 0, true))

const retryLabel = computed(() => {
  if (props.state === 'failed') return t('billing.open.tryAgain')
  return props.state === 'action_required'
    ? t('limitReached.reload.check')
    : t('limitReached.reload.checkAgain')
})
</script>
