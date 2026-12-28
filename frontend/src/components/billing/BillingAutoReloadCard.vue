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
        <p v-if="offered" class="mt-1 text-sm txt-secondary">{{ $t('billing.auto.intro') }}</p>
      </div>
      <button
        v-if="offered"
        type="button"
        role="switch"
        :aria-checked="settings.auto"
        :aria-label="$t('billing.auto.title')"
        :aria-describedby="blocked ? 'auto-reload-blocked' : undefined"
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
      <p
        v-if="blocked"
        id="auto-reload-blocked"
        class="mt-2 text-sm txt-secondary"
        data-testid="text-auto-reload-blocked"
      >
        {{ $t(`billing.auto.blocked.${blocked}`) }}
      </p>
    </template>

    <!-- The rule reads left to right: when this is left, add this much, at most this often. -->
    <div class="mt-5 grid gap-4" :class="offered ? 'sm:grid-cols-3' : 'sm:max-w-xs'">
      <BillingReloadSelect
        v-if="offered && triggerOptions.length > 0"
        v-model="trigger"
        :label="$t('billing.auto.fields.trigger')"
        :options="triggerOptions"
        :disabled="busy"
        test-id="select-reload-trigger"
      />
      <BillingReloadSelect
        v-model="amount"
        :label="$t('billing.auto.fields.amount')"
        :options="amountOptions"
        :placeholder="$t('billing.auto.fields.choose')"
        :disabled="busy"
        :invalid="amountMissing"
        described-by="reload-amount-error"
        test-id="select-reload-amount"
      />
      <BillingReloadSelect
        v-if="offered && capOptions.length > 1"
        v-model="cap"
        :label="$t('billing.auto.fields.cap')"
        :options="capOptions"
        :disabled="busy"
        test-id="select-reload-cap"
      />
    </div>
    <p class="mt-2 text-sm txt-secondary">{{ $t('billing.amount.hint') }}</p>
    <p
      v-if="amountMissing"
      id="reload-amount-error"
      class="mt-2 text-sm text-red-600 dark:text-red-400"
      role="alert"
      data-testid="error-reload-amount"
    >
      {{
        $t('billing.errors.amountRange', {
          min: euros(settings.limits.min_eur),
          max: euros(settings.limits.max_eur),
        })
      }}
    </p>
    <button
      v-if="changed"
      type="button"
      class="btn-primary mt-4 px-4 py-2.5 text-sm font-medium disabled:opacity-50 disabled:cursor-not-allowed"
      :disabled="busy"
      data-testid="btn-save-reload"
      @click="save"
    >
      {{ $t('billing.amount.save') }}
    </button>

    <BillingSavedCard
      class="mt-6"
      :payer="settings.payer"
      :card="card"
      :label="cardLabel"
      :busy="busy"
      @portal="emit('portal')"
    />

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
 * The automated reload of the usage budget as one rule a person sets: when
 * this much is left, add this much, at most this often in a billing month.
 * Next to it are the switch, the payment method it charges
 * ({@link BillingSavedCard}), and how many reloads the month has had.
 *
 * The card decides nothing about money. It shows what the server holds and
 * tells its parent what the person asked for (`set-auto`, `save`, `portal`);
 * the parent confirms and calls the server. The three numbers are dropdowns
 * that offer only what the server accepts. The switch cannot be turned on
 * while something the automated reload needs is missing, and the card says
 * what. It can always be turned off.
 *
 * The amount is the one a reload by hand charges as well, so it is shown
 * with the switch off. Where the operator has not switched the automated
 * reload on, and the account never did, the card is the amount and the
 * payment method alone: nothing is said about a switch nobody can use.
 */
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowPathIcon, EnvelopeIcon, ShieldCheckIcon } from '@heroicons/vue/24/outline'
import BillingReloadSelect from '@/components/billing/BillingReloadSelect.vue'
import BillingSavedCard from '@/components/billing/BillingSavedCard.vue'
import type { ReloadCard, ReloadNumbers, ReloadSettings } from '@/services/api/subscriptionApi'
import { formatEuros } from '@/utils/formatPrice'
import { amountChoices, changedNumbers, lineChoices, lineUnder, ruleOf } from '@/utils/reloadRule'

const props = defineProps<{
  settings: ReloadSettings
  /** The saved method as the provider answered; null while it was not asked. */
  card: ReloadCard | null
  /** The saved method in words, or null when none is known. */
  cardLabel: string | null
  busy: boolean
}>()

const emit = defineEmits<{
  /** Switch the automated reload on, with the rule as the card shows it, or off. */
  'set-auto': [on: boolean, numbers: ReloadNumbers | null]
  /** Store other numbers: the whole rule while it is on, what changed while it is off. */
  save: [numbers: ReloadNumbers]
  /** Open the customer portal of the payment provider. */
  portal: []
}>()

const { t } = useI18n()

const amount = ref<number | null>(props.settings.amount_eur)
const trigger = ref(props.settings.trigger_eur)
const cap = ref(props.settings.cap)
/** The switch was asked for without an amount. */
const asked = ref(false)
// What the server holds replaces what was picked: after a save, and when it changed elsewhere.
watch(
  [() => props.settings.amount_eur, () => props.settings.trigger_eur, () => props.settings.cap],
  ([storedAmount, storedTrigger, storedCap]) => {
    amount.value = storedAmount
    trigger.value = storedTrigger
    cap.value = storedCap
  }
)
// A reload has to lift the budget over the line that started it.
watch(amount, (picked) => {
  const under = picked === null ? null : lineUnder(picked)
  if (picked !== null && trigger.value >= picked && under !== null) trigger.value = under
})

/** Whole euros without cents, anything else with them. */
const euros = (value: number): string => formatEuros(value, Number.isInteger(value))
const asOptions = (values: number[]) => values.map((value) => ({ value, label: euros(value) }))

const amountOptions = computed(() => asOptions(amountChoices(props.settings)))
const triggerOptions = computed(() =>
  asOptions(lineChoices(props.settings, amount.value, trigger.value))
)

const capOptions = computed(() =>
  Array.from({ length: props.settings.limits.max_per_period }, (_, index) => ({
    value: index + 1,
    label: t('billing.auto.fields.capOption', index + 1),
  }))
)

const picked = computed(() => ({ amount: amount.value, trigger: trigger.value, cap: cap.value }))
/** The numbers that differ from what the server holds. */
const changes = computed(() => changedNumbers(props.settings, picked.value))
const changed = computed(() => Object.keys(changes.value).length > 0)
/** The rule as the card shows it: a consent is sent with all of it. */
const rule = computed(() => ruleOf(props.settings, picked.value))
const amountMissing = computed(() => asked.value && amount.value === null)

/** Whether the automated reload is something this account can have, or already has. */
const offered = computed(() => props.settings.auto_available || props.settings.auto)

/** What keeps the automated reload from being switched on, or null. */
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
    trigger: euros(props.settings.trigger_eur),
    cap: props.settings.cap,
  })
)

function toggle(): void {
  if (props.settings.auto) {
    emit('set-auto', false, null)
    return
  }
  asked.value = amount.value === null
  if (amount.value !== null) emit('set-auto', true, rule.value)
}

function save(): void {
  if (!changed.value) return
  // While it is on, other numbers are a new consent to the whole rule.
  emit('save', props.settings.auto ? rule.value : changes.value)
}
</script>
