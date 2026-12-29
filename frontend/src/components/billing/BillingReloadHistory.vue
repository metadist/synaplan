<template>
  <section
    class="surface-card rounded-lg p-6"
    data-testid="section-reload-history"
    aria-labelledby="reload-history-title"
  >
    <h2 id="reload-history-title" class="type-section txt-primary flex items-center gap-2">
      <DocumentTextIcon class="w-5 h-5" aria-hidden="true" />
      {{ $t('billing.history.title') }}
    </h2>
    <p class="mt-1 text-sm txt-secondary">{{ $t('billing.history.intro') }}</p>

    <p v-if="rows.length === 0" class="mt-4 text-sm txt-secondary" data-testid="state-no-reloads">
      {{ $t('billing.history.empty') }}
    </p>

    <ul v-else class="mt-4 divide-y divide-light-border/30 dark:divide-dark-border/20">
      <li
        v-for="row in rows"
        :key="row.id"
        class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 py-3"
        data-testid="row-reload"
      >
        <div class="min-w-0">
          <p class="text-sm font-medium txt-primary">
            {{ euros(row.amount_eur) }}
            <span class="font-normal txt-secondary">
              · {{ $t(`billing.history.trigger.${row.trigger}`) }}
            </span>
          </p>
          <p class="text-xs txt-secondary">{{ day(row.paid_at ?? row.created_at) }}</p>
        </div>
        <div class="flex items-center gap-3">
          <span class="status-pill" :class="pillClass(row.state)" :data-state="row.state">
            {{ $t(`billing.history.state.${row.state}`) }}
          </span>
          <button
            v-if="row.has_invoice"
            type="button"
            class="btn-secondary px-4 py-2.5 text-sm font-medium inline-flex items-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed"
            :disabled="busy"
            :aria-label="
              $t('billing.history.invoiceOf', {
                amount: euros(row.amount_eur),
                date: day(row.paid_at ?? row.created_at),
              })
            "
            data-testid="btn-reload-invoice"
            @click="emit('open-invoice', row.id)"
          >
            <ArrowTopRightOnSquareIcon class="w-5 h-5" aria-hidden="true" />
            {{ $t('billing.history.invoice') }}
          </button>
        </div>
      </li>
    </ul>
  </section>
</template>

<script setup lang="ts">
/**
 * The reloads of the account, newest first: what each one added, whether it
 * started by itself, where it stands, and a way to its invoice.
 *
 * The amount is the credit, excluding tax. The invoice at the payment
 * provider carries the tax; its page is asked for at the click, because
 * such a page does not stay valid for ever.
 */
import { ArrowTopRightOnSquareIcon, DocumentTextIcon } from '@heroicons/vue/24/outline'
import { useDateFormat } from '@/composables/useDateFormat'
import type { ReloadHistoryRow } from '@/services/api/subscriptionApi'
import { formatEuros } from '@/utils/formatPrice'

defineProps<{
  rows: ReloadHistoryRow[]
  busy: boolean
}>()

const emit = defineEmits<{
  /** Open the invoice of this reload. */
  'open-invoice': [reloadId: number]
}>()

const { formatDate } = useDateFormat()

const euros = (amount: number): string => formatEuros(amount)
const day = (timestamp: number): string => formatDate(new Date(timestamp * 1000))

function pillClass(state: ReloadHistoryRow['state']): string {
  if (state === 'paid') return 'status-pill--success'
  return state === 'failed' ? 'status-pill--error' : 'status-pill--warning'
}
</script>
