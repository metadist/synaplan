<template>
  <section
    class="surface-card rounded-lg p-6"
    data-testid="section-auto-reload"
    aria-labelledby="auto-reload-title"
  >
    <div class="flex items-start justify-between gap-4">
      <div class="min-w-0">
        <h2 id="auto-reload-title" class="type-section txt-primary flex items-center gap-2">
          <ArrowPathIcon class="w-5 h-5" aria-hidden="true" />
          {{ $t(offered ? 'billing.auto.title' : 'billing.amount.label') }}
          <span
            v-if="offered"
            class="status-pill"
            :class="statusPill"
            :data-state="status"
            data-testid="pill-auto-reload"
          >
            {{ $t(`billing.auto.status.${status}`) }}
          </span>
        </h2>
        <p v-if="offered" class="mt-1 text-sm txt-secondary">
          {{ $t('billing.auto.intro', { trigger: triggerShown }) }}
        </p>
      </div>
      <button
        v-if="offered"
        type="button"
        role="switch"
        :aria-checked="settings.auto"
        :aria-label="$t('billing.auto.title')"
        :disabled="busy || (!settings.auto && blocked !== null)"
        class="relative inline-flex h-6 w-11 flex-shrink-0 items-center rounded-full bg-transparent focus:outline-none focus:ring-2 focus:ring-[var(--brand)] disabled:opacity-50 disabled:cursor-not-allowed"
        data-testid="toggle-auto-reload"
        @click="toggle"
      >
        <!-- The track colour sits on an inner element: the V2 design flattens the background of every [role="switch"]. -->
        <span
          class="pointer-events-none absolute inset-0 rounded-full transition-colors"
          :class="settings.auto ? 'bg-[var(--brand)]' : 'bg-[var(--status-neutral)]'"
        />
        <span
          class="relative inline-block h-4 w-4 transform rounded-full bg-white transition-transform"
          :class="settings.auto ? 'translate-x-6' : 'translate-x-1'"
        />
      </button>
    </div>

    <template v-if="offered">
      <p class="mt-4 text-sm txt-primary" data-testid="text-auto-reload-status">
        {{ statusLine }}
      </p>
      <p v-if="blocked" class="mt-2 text-sm txt-secondary" data-testid="text-auto-reload-blocked">
        {{ $t(`billing.auto.blocked.${blocked}`) }}
      </p>
    </template>

    <fieldset class="border-0 p-0 m-0 min-w-0" :class="offered ? 'mt-6' : 'mt-1'">
      <!-- Without the automatic reload the amount is the card's own heading. -->
      <legend :class="offered ? 'txt-primary font-medium' : 'sr-only'">
        {{ $t('billing.amount.label') }}
      </legend>
      <p class="mt-1 text-sm txt-secondary">
        {{ $t('billing.amount.hint', { min: minShown, max: maxShown }) }}
      </p>
      <div class="mt-3 flex flex-wrap items-center gap-2">
        <button
          v-for="preset in presets"
          :key="preset"
          type="button"
          class="px-4 py-2.5 text-sm font-medium"
          :class="picked === preset ? 'btn-primary' : 'btn-secondary'"
          :aria-pressed="picked === preset"
          :data-testid="`btn-amount-${preset}`"
          @click="picked = preset"
        >
          {{ euros(preset) }}
        </button>
        <label class="flex items-center gap-2 text-sm txt-secondary">
          {{ $t('billing.amount.other') }}
          <input
            type="number"
            inputmode="numeric"
            step="1"
            :min="settings.limits.min_eur"
            :max="settings.limits.max_eur"
            :value="picked ?? ''"
            class="w-24 px-3 py-2 rounded-xl surface-card border border-light-border/30 dark:border-dark-border/20 txt-primary text-sm focus:ring-2 focus:ring-[var(--brand)] focus:outline-none"
            data-testid="input-reload-amount"
            @input="onCustom"
            @keydown.enter.prevent="save"
          />
          €
        </label>
        <button
          v-if="changed"
          type="button"
          class="btn-primary px-4 py-2.5 text-sm font-medium disabled:opacity-50 disabled:cursor-not-allowed"
          :disabled="busy || !valid"
          data-testid="btn-save-reload-amount"
          @click="save"
        >
          {{ $t('billing.amount.save') }}
        </button>
      </div>
      <p
        v-if="(changed || asked) && !valid"
        class="mt-2 text-sm text-red-600 dark:text-red-400"
        data-testid="error-reload-amount"
      >
        {{ $t('billing.errors.amountRange', { min: minShown, max: maxShown }) }}
      </p>
    </fieldset>

    <div class="mt-6">
      <p class="txt-primary font-medium">{{ $t('billing.card.label') }}</p>
      <div class="mt-2 flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm txt-secondary flex items-center gap-2" data-testid="text-saved-card">
          <CreditCardIcon class="w-5 h-5" aria-hidden="true" />
          {{ cardLine }}
        </p>
        <button
          v-if="settings.payer === 'stripe'"
          type="button"
          class="btn-secondary px-4 py-2.5 text-sm font-medium disabled:opacity-50 disabled:cursor-not-allowed"
          :disabled="busy"
          data-testid="btn-change-card"
          @click="emit('portal')"
        >
          {{ $t(cardLabel ? 'billing.card.change' : 'billing.card.add') }}
        </button>
      </div>
    </div>

    <ul
      v-if="offered"
      class="mt-6 space-y-2 text-sm txt-secondary"
      data-testid="list-auto-reload-facts"
    >
      <li class="flex items-start gap-2">
        <ShieldCheckIcon class="w-5 h-5 flex-shrink-0" aria-hidden="true" />
        {{ $t('billing.auto.capLine', { cap: settings.cap, count: settings.reloads_this_period }) }}
      </li>
      <li class="flex items-start gap-2">
        <EnvelopeIcon class="w-5 h-5 flex-shrink-0" aria-hidden="true" />
        {{ $t('billing.auto.receiptLine') }}
      </li>
    </ul>
  </section>
</template>

<script setup lang="ts">
/**
 * The automatic reload of the usage budget: a switch, the amount, the
 * payment method it charges, and the limits that keep it safe.
 *
 * The card decides nothing about money. It shows what the server holds and
 * tells its parent what the person asked for (`set-auto`, `save-amount`,
 * `portal`); the parent confirms and calls the server. The switch cannot be
 * turned on while something the automatic reload needs is missing, and the
 * card says what. It can always be turned off.
 *
 * The amount is the one a reload by hand charges as well, so the picker
 * works with the switch off. Where the operator has not switched the
 * automatic reload on, and the account never did, the card is the amount
 * and the payment method alone: nothing is said about a switch nobody can
 * use.
 */
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  ArrowPathIcon,
  CreditCardIcon,
  EnvelopeIcon,
  ShieldCheckIcon,
} from '@heroicons/vue/24/outline'
import type { ReloadCard, ReloadSettings } from '@/services/api/subscriptionApi'
import { formatEuros } from '@/utils/formatPrice'

/** The amounts offered as buttons, where the install allows them. */
const PRESETS = [10, 20, 50, 100]

const props = defineProps<{
  settings: ReloadSettings
  /** The saved method as the provider answered; null while it was not asked. */
  card: ReloadCard | null
  /** The saved method in words, or null when none is known. */
  cardLabel: string | null
  busy: boolean
}>()

const emit = defineEmits<{
  /** Switch the automatic reload on, for this amount, or off. */
  'set-auto': [on: boolean, amount: number | null]
  /** Store another reload amount. */
  'save-amount': [amount: number]
  /** Open the customer portal of the payment provider. */
  portal: []
}>()

const { t } = useI18n()

const picked = ref<number | null>(props.settings.amount_eur)
/** The switch was asked for without an amount that can be charged. */
const asked = ref(false)
watch(
  () => props.settings.amount_eur,
  (stored) => {
    picked.value = stored
  }
)

const euros = (amount: number): string => formatEuros(amount, true)
const minShown = computed(() => euros(props.settings.limits.min_eur))
const maxShown = computed(() => euros(props.settings.limits.max_eur))
const triggerShown = computed(() => formatEuros(props.settings.limits.trigger_eur))

const presets = computed(() =>
  PRESETS.filter(
    (amount) => amount >= props.settings.limits.min_eur && amount <= props.settings.limits.max_eur
  )
)

const changed = computed(() => picked.value !== props.settings.amount_eur)
const valid = computed(() => {
  const amount = picked.value
  return (
    amount !== null &&
    Number.isInteger(amount) &&
    amount >= props.settings.limits.min_eur &&
    amount <= props.settings.limits.max_eur
  )
})

/** Whether the automatic reload is something this account can have, or already has. */
const offered = computed(() => props.settings.auto_available || props.settings.auto)

/** What keeps the automatic reload from being switched on, or null. */
const blocked = computed<'paused' | 'noSubscription' | 'noCard' | null>(() => {
  if (!props.settings.auto_available) return 'paused'
  if (props.settings.payer !== 'stripe') return 'noSubscription'
  // Only a card the provider answered about is known to be missing.
  return props.card?.known === true && props.card.card === null ? 'noCard' : null
})

const status = computed<'on' | 'off' | 'paused'>(() => {
  if (!props.settings.auto) return 'off'
  return props.settings.auto_available ? 'on' : 'paused'
})

const statusPill = computed(() => {
  if (status.value === 'on') return 'status-pill--success'
  return status.value === 'paused' ? 'status-pill--warning' : 'status-pill--neutral'
})

const statusLine = computed(() =>
  t(`billing.auto.line.${status.value}`, {
    amount: euros(props.settings.amount_eur ?? 0),
    trigger: triggerShown.value,
  })
)

const cardLine = computed(() => {
  if (props.cardLabel === null) {
    return t(props.card?.known === false ? 'billing.card.unknown' : 'billing.card.none')
  }
  const saved = props.card?.card
  if (!saved || saved.exp_month === null || saved.exp_year === null) return props.cardLabel
  const expires = `${String(saved.exp_month).padStart(2, '0')}/${saved.exp_year}`
  return t('billing.card.expires', { card: props.cardLabel, date: expires })
})

function onCustom(event: Event): void {
  const text = (event.target as HTMLInputElement).value
  picked.value = text === '' ? null : Number(text)
}

function toggle(): void {
  if (props.settings.auto) {
    emit('set-auto', false, null)
    return
  }
  asked.value = !valid.value
  if (valid.value) emit('set-auto', true, picked.value)
}

function save(): void {
  if (changed.value && valid.value && picked.value !== null) emit('save-amount', picked.value)
}
</script>
