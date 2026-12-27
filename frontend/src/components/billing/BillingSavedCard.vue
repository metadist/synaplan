<template>
  <div>
    <p class="txt-primary font-medium">{{ $t('billing.card.label') }}</p>
    <div class="mt-2 flex flex-wrap items-center justify-between gap-3">
      <p class="text-sm txt-secondary flex items-center gap-2" data-testid="text-saved-card">
        <CreditCardIcon class="w-5 h-5" aria-hidden="true" />
        {{ line }}
      </p>
      <button
        v-if="payer === 'stripe'"
        type="button"
        class="btn-secondary px-4 py-2.5 text-sm font-medium disabled:opacity-50 disabled:cursor-not-allowed"
        :disabled="busy"
        data-testid="btn-change-card"
        @click="emit('portal')"
      >
        {{ $t(missing ? 'billing.card.add' : 'billing.card.change') }}
      </button>
    </div>
  </div>
</template>

<script setup lang="ts">
/**
 * The payment method a reload charges, and the way to change it.
 *
 * It says only what is known. A subscription that is paid by card has a
 * saved method also while the provider was not asked yet, or did not
 * answer: the line says that, and never "no card", because the server
 * would charge that card. "No card" is said when the provider answered
 * that none is saved, and for an account without a subscription paid by
 * card, which pays every reload on the page of its invoice.
 */
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { CreditCardIcon } from '@heroicons/vue/24/outline'
import type { ReloadCard, ReloadSettings } from '@/services/api/subscriptionApi'

const props = defineProps<{
  payer: ReloadSettings['payer']
  /** The saved method as the provider answered; null while it was not asked. */
  card: ReloadCard | null
  /** The saved method in words, or null when none is known. */
  label: string | null
  busy: boolean
}>()

const emit = defineEmits<{
  /** Open the customer portal of the payment provider. */
  portal: []
}>()

const { t } = useI18n()

/** The provider answered, and no method is saved. */
const missing = computed(() => props.card?.known === true && props.card.card === null)

const line = computed(() => {
  if (props.label === null) {
    if (props.payer !== 'stripe' || missing.value) return t('billing.card.none')
    return t(props.card === null ? 'billing.card.reading' : 'billing.card.unknown')
  }
  const saved = props.card?.card
  if (!saved || saved.exp_month === null || saved.exp_year === null) return props.label
  const expires = `${String(saved.exp_month).padStart(2, '0')}/${saved.exp_year}`
  return t('billing.card.expires', { card: props.label, date: expires })
})
</script>
