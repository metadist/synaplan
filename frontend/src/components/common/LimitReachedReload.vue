<template>
  <div v-if="settings?.replaces_topup" class="flex flex-col gap-3" data-testid="limit-reload">
    <p
      v-if="state === 'failed'"
      class="text-sm text-red-600 dark:text-red-400 text-center"
      data-testid="reload-failed"
    >
      {{ $t('limitReached.reload.failed') }}
    </p>
    <p
      v-else-if="state === 'action_required'"
      class="text-sm txt-secondary text-center"
      data-testid="reload-action-required"
    >
      {{ $t('limitReached.reload.actionRequired', { amount: openAmount }) }}
    </p>
    <p
      v-else-if="state === 'pending'"
      class="text-sm txt-secondary text-center"
      data-testid="reload-pending"
    >
      {{ $t('limitReached.reload.pending', { amount: openAmount }) }}
    </p>
    <p v-else class="text-sm txt-secondary text-center">
      {{ $t('limitReached.reload.sentence') }}
    </p>

    <!-- The invoice page: the way to pay when no card is saved, or the bank asks. -->
    <a
      v-if="hostedUrl && state !== 'none'"
      :href="hostedUrl"
      target="_blank"
      rel="noopener noreferrer"
      class="w-full px-4 py-2.5 text-sm font-medium flex items-center justify-center gap-2"
      :class="state === 'action_required' ? 'btn-primary' : 'btn-secondary'"
      data-testid="link-reload-invoice"
    >
      <Icon icon="heroicons:arrow-top-right-on-square" class="w-5 h-5" />
      {{ $t('limitReached.reload.openInvoice') }}
    </a>

    <button
      type="button"
      class="w-full px-4 py-2.5 text-sm font-medium flex items-center justify-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed"
      :class="state === 'action_required' ? 'btn-secondary' : 'btn-primary'"
      :disabled="busy"
      :data-testid="state === 'none' ? 'btn-reload' : 'btn-reload-retry'"
      @click="state === 'none' ? reload() : retry()"
    >
      <Icon v-if="busy" icon="heroicons:arrow-path" class="w-5 h-5 animate-spin" />
      {{ buttonLabel }}
    </button>
    <!-- The amount on the button is usage: where the install adds tax, it comes on top. -->
    <p
      v-if="amountOnButton !== null"
      class="text-sm txt-secondary text-center"
      data-testid="reload-tax-line"
    >
      {{ $t('limitReached.reload.taxLine', { amount: amountOnButton }) }}
    </p>

    <p
      v-if="error"
      class="text-sm text-red-600 dark:text-red-400 text-center"
      data-testid="reload-error"
    >
      {{ error }}
    </p>

    <!-- The provider needs a billing address before it can invoice: the portal takes it. -->
    <button
      v-if="needsAddress"
      type="button"
      class="btn-secondary w-full px-4 py-2.5 text-sm font-medium flex items-center justify-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed"
      :disabled="busy"
      data-testid="btn-reload-portal"
      @click="openPortal"
    >
      {{ $t('limitReached.reload.addAddress') }}
    </button>

    <!-- The billing page: another amount, and the reload that needs no click next time. -->
    <a
      v-if="settings.payer !== 'other'"
      :href="BILLING_PAGE"
      class="text-sm txt-brand text-center hover:underline"
      data-testid="link-reload-settings"
      @click.prevent="emit('leave', BILLING_PAGE)"
    >
      {{ $t(autoOpen ? 'billing.auto.fromDialog' : 'billing.amount.other') }}
    </a>
  </div>
</template>

<script setup lang="ts">
/**
 * The reload offer of the limit dialog: "Reload €10" for an account on a
 * seat, where the other levels are offered a top-up.
 *
 * The server decides who is offered a reload (`replaces_topup` of
 * `GET /api/v1/subscription/reload`) and what it costs, so no level and no
 * amount is written here. The component tells the dialog through
 * `v-model:offered`: null until the settings are read, then true or false.
 * The dialog shows its top-up only for false.
 *
 * A click charges once (`reload/now`). A paid reload closes the dialog
 * (`reloaded`). A declined card shows "We could not charge your card" with
 * a retry, which charges once more (`reload/retry`). When no card is saved
 * or the bank wants a confirmation, the person pays on the invoice page and
 * comes back to check.
 *
 * The dialog keeps the id and the amount of the reload that is open. Every
 * later click asks about that reload and names that amount: the person may
 * have changed their own amount since, and Stripe may have booked the
 * payment before they click "I have paid". An answer that is none of the
 * states shown here makes the dialog read the server again before it offers
 * a charge.
 *
 * When the payment provider cannot work out the tax because it has no
 * address of the customer, the reload was ended and nothing was charged.
 * The dialog says that a billing address is needed and offers the customer
 * portal, where the person enters one.
 *
 * An administrator who acts as the person is refused every charge
 * (`IMPERSONATION`): only the person can agree to pay. The dialog says so.
 *
 * The amount on the button is usage. Where the install adds tax, the card
 * is charged more, so the line under the button says "plus VAT where it
 * applies".
 */
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Icon } from '@iconify/vue'
import { useNotification } from '@/composables/useNotification'
import { ApiError } from '@/services/api/httpClient'
import {
  subscriptionApi,
  type ReloadCharge,
  type ReloadSettings,
} from '@/services/api/subscriptionApi'
import { formatPlanPrice } from '@/utils/formatPrice'

/** Whether a reload replaces the dialog's top-up. Null while that is not known. */
const offered = defineModel<boolean | null>('offered', { default: null })

const emit = defineEmits<{
  /** The budget was reloaded: the person can send again. */
  reloaded: []
  /** The person goes to the billing page: the dialog closes and takes them there. */
  leave: [to: string]
}>()

const { t } = useI18n()
const { success } = useNotification()

/** Where the reload is managed: another amount, the automatic reload, the invoices. */
const BILLING_PAGE = '/settings/billing'

/** The states of a reload that is open, each with a text and a button of its own. */
const OPEN_STATES: ReloadCharge['state'][] = ['pending', 'failed', 'action_required']

const settings = ref<ReloadSettings | null>(null)
const state = ref<ReloadCharge['state']>('none')
/** The reload that is open, and what it charges. Null while none is. */
const reloadId = ref<number | null>(null)
const openAmount = ref<number | null>(null)
const hostedUrl = ref<string | null>(null)
const busy = ref(false)
const error = ref<string | null>(null)
/** The provider refused the reload for want of a billing address. */
const needsAddress = ref(false)

/** The codes of a refusal that has a text of its own. Every other failure gets the general one. */
const REFUSALS: Record<string, string> = {
  RELOAD_AMOUNT_CHANGED: 'limitReached.reload.amountChanged',
  RELOAD_TAX_LOCATION_MISSING: 'limitReached.reload.addressNeeded',
  IMPERSONATION: 'limitReached.reload.impersonation',
}

/** The automatic reload can be switched on and is not: the link to the billing page names it. */
const autoOpen = computed(() => settings.value?.auto_available === true && !settings.value.auto)

const buttonLabel = computed(() => {
  switch (state.value) {
    case 'failed':
      return t('limitReached.reload.retry', { amount: openAmount.value })
    case 'action_required':
      return t('limitReached.reload.check')
    case 'pending':
      return t('limitReached.reload.checkAgain')
    default:
      return t('limitReached.reload.button', { amount: settings.value?.amount_eur })
  }
})

/**
 * The amount the button names, or null when it names none. The line under
 * the button says that it is usage: the server does not tell whether tax
 * comes on top on this install, so the line is shown whenever an amount is.
 */
const amountOnButton = computed<number | null>(() => {
  if (state.value === 'none') return settings.value?.amount_eur ?? null
  return state.value === 'failed' ? openAmount.value : null
})

/**
 * Reads the reload as the server holds it. A read that fails keeps the
 * last answer, with its error and its buttons. Only a dialog that never had
 * an answer leaves the offer to its top-up.
 */
async function load(): Promise<void> {
  try {
    const loaded = await subscriptionApi.getReload()
    settings.value = loaded
    state.value = loaded.state
    reloadId.value = loaded.reload_id
    openAmount.value = loaded.reload_amount_eur
    hostedUrl.value = loaded.hosted_invoice_url
    offered.value = loaded.replaces_topup
  } catch {
    if (settings.value === null) offered.value = false
  }
}

/** Runs one charging call and shows where the reload stands afterwards. */
async function charge(call: () => Promise<ReloadCharge>): Promise<void> {
  if (busy.value) return
  busy.value = true
  error.value = null
  needsAddress.value = false
  try {
    const outcome = await call()
    if (outcome.state === 'paid') {
      const credited = formatPlanPrice(outcome.credit_eur ?? outcome.amount_eur, 'EUR')
      success(t('limitReached.reload.done', { amount: credited }))
      emit('reloaded')
      return
    }
    if (!OPEN_STATES.includes(outcome.state)) {
      // Given up, or a state this dialog does not know: read what applies now.
      await load()
      return
    }
    state.value = outcome.state
    reloadId.value = outcome.reload_id
    openAmount.value = outcome.amount_eur
    hostedUrl.value = outcome.hosted_invoice_url
  } catch (failure) {
    const code = failure instanceof ApiError ? failure.code : undefined
    error.value = t((code && REFUSALS[code]) || 'limitReached.reload.error')
    needsAddress.value = code === 'RELOAD_TAX_LOCATION_MISSING'
    // Show what is stored now: another amount, or a reload that is already open.
    await load()
  } finally {
    busy.value = false
  }
}

function reload(): Promise<void> {
  const amount = settings.value?.amount_eur
  // No amount: the level has no default reload and the person chose none.
  return amount == null ? Promise.resolve() : charge(() => subscriptionApi.reloadNow(amount))
}

/** Sends the person to the customer portal of the payment provider, where they enter their address. */
async function openPortal(): Promise<void> {
  if (busy.value) return
  busy.value = true
  try {
    window.location.href = (await subscriptionApi.createPortalSession()).url
  } catch {
    error.value = t('limitReached.reload.error')
    busy.value = false
  }
}

function retry(): Promise<void> {
  const amount = openAmount.value
  const id = reloadId.value
  // Without the amount of the open reload there is nothing to confirm: read it first.
  return amount === null ? load() : charge(() => subscriptionApi.retryReload(amount, id))
}

onMounted(() => {
  // The dialog may hold the answer of an earlier opening.
  offered.value = null
  return load()
})
</script>
