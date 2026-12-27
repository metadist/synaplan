/**
 * The usage budget of the signed-in account and its reloads, for the
 * billing page: what is left, the reload that is open, the automatic
 * reload, the saved payment method and the reloads so far.
 *
 * The server decides everything that costs money: who may reload, the
 * amounts, and what a click charges. This composable asks, shows the
 * answer, and reads the server again after every call that could have
 * changed it, so the page never shows a state it worked out itself.
 *
 * Every charge and every change of the automatic reload is confirmed in a
 * dialog first. Switching the automatic reload on, or changing its amount
 * while it is on, is the person's consent to be charged without a click:
 * the dialog names the amount, the trigger and the monthly cap, and has a
 * box to tick.
 */
import { computed, onUnmounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useDialog } from '@/composables/useDialog'
import { useNotification } from '@/composables/useNotification'
import { ApiError } from '@/services/api/httpClient'
import {
  subscriptionApi,
  type BudgetStatus,
  type ReloadCard,
  type ReloadCharge,
  type ReloadHistoryRow,
  type ReloadSettings,
} from '@/services/api/subscriptionApi'
import { formatEuros } from '@/utils/formatPrice'

/** The refusals that have a text of their own. Every other failure gets the general one. */
const REFUSALS: Record<string, string> = {
  RELOAD_AMOUNT_CHANGED: 'limitReached.reload.amountChanged',
  RELOAD_TAX_LOCATION_MISSING: 'limitReached.reload.addressNeeded',
  IMPERSONATION: 'limitReached.reload.impersonation',
  RELOAD_NEEDS_SAVED_CARD: 'billing.errors.needsCard',
  PAYER_NOT_STRIPE: 'billing.errors.otherPayer',
  RELOAD_AMOUNT_TOO_LOW: 'billing.errors.amountRange',
  RELOAD_AMOUNT_INVALID: 'billing.errors.amountRange',
  RELOAD_IN_PROGRESS: 'billing.errors.inProgress',
  RELOAD_ALREADY_OPEN: 'billing.errors.alreadyOpen',
  RELOAD_GATEWAY_UNAVAILABLE: 'billing.errors.provider',
}

/** How long the server's own check after a consent may take before the page reads again. */
const RECHECK_AFTER_MS = 4000

type ReloadData = ReturnType<typeof reloadData>
type ReloadState = ReloadData & ReturnType<typeof reloadRunner>

export function useBillingReload() {
  const data = reloadData()
  const state: ReloadState = { ...data, ...reloadRunner(data) }
  return {
    settings: state.settings,
    budget: state.budget,
    card: state.card,
    cardLabel: state.cardLabel,
    history: state.history,
    loading: state.loading,
    loadFailed: state.loadFailed,
    busy: state.busy,
    error: state.error,
    needsAddress: state.needsAddress,
    load: state.load,
    ...reloadCharges(state),
    ...autoReloadChoice(state),
    ...reloadLinks(state),
  }
}

/** What the page holds, and how it is read. */
function reloadData() {
  const { t } = useI18n()

  const settings = ref<ReloadSettings | null>(null)
  const budget = ref<BudgetStatus | null>(null)
  /** Null until the provider was asked; `known: false` when it did not say. */
  const card = ref<ReloadCard | null>(null)
  const history = ref<ReloadHistoryRow[]>([])
  const loading = ref(true)
  const loadFailed = ref(false)
  const busy = ref(false)
  const error = ref<string | null>(null)
  /** The provider refused a reload for want of a billing address. */
  const needsAddress = ref(false)

  /** The saved card or Link in words, or null when none is known. */
  const cardLabel = computed<string | null>(() => {
    const saved = card.value?.card
    if (!saved) return null
    if (saved.kind === 'link') return t('billing.card.link')
    return t('billing.card.card', {
      brand: brandName(saved.brand) || t('billing.card.generic'),
      last4: saved.last4 ?? '····',
    })
  })

  const limits = computed(() => {
    const loaded = settings.value
    return {
      min: formatEuros(loaded?.limits.min_eur ?? 0, true),
      max: formatEuros(loaded?.limits.max_eur ?? 0, true),
      trigger: formatEuros(loaded?.limits.trigger_eur ?? 0),
      cap: loaded?.cap ?? 0,
    }
  })

  /** Reads the budget and the reload settings. Without them the page has nothing to show. */
  async function load(): Promise<void> {
    try {
      const [loadedSettings, loadedBudget] = await Promise.all([
        subscriptionApi.getReload(),
        subscriptionApi.getBudget(),
      ])
      settings.value = loadedSettings
      budget.value = loadedBudget
      loadFailed.value = false
    } catch {
      loadFailed.value = settings.value === null
    } finally {
      loading.value = false
    }
    if (settings.value?.replaces_topup) await loadRecords()
  }

  /** The saved method and the reloads so far. The page works without either. */
  async function loadRecords(): Promise<void> {
    const [loadedCard, loadedHistory] = await Promise.allSettled([
      settings.value?.payer === 'stripe' ? subscriptionApi.getReloadCard() : Promise.resolve(null),
      subscriptionApi.getReloadHistory(),
    ])
    if (loadedCard.status === 'fulfilled') card.value = loadedCard.value
    if (loadedHistory.status === 'fulfilled') history.value = loadedHistory.value.reloads
  }

  return {
    settings,
    budget,
    card,
    cardLabel,
    history,
    loading,
    loadFailed,
    busy,
    error,
    needsAddress,
    limits,
    load,
  }
}

/** The one way a call that may charge or change the reload runs. */
function reloadRunner(data: ReloadData) {
  const { t } = useI18n()

  function fail(failure: unknown): void {
    const code = failure instanceof ApiError ? failure.code : undefined
    data.error.value = t((code && REFUSALS[code]) || 'limitReached.reload.error', {
      min: data.limits.value.min,
      max: data.limits.value.max,
    })
    data.needsAddress.value = code === 'RELOAD_TAX_LOCATION_MISSING'
  }

  /** Runs the call, then shows what the server holds now. True when the call worked. */
  async function run<T>(call: () => Promise<T>, done?: (answer: T) => void): Promise<boolean> {
    if (data.busy.value) return false
    data.busy.value = true
    data.error.value = null
    data.needsAddress.value = false
    let worked = false
    try {
      const answer = await call()
      worked = true
      done?.(answer)
    } catch (failure) {
      fail(failure)
    }
    await data.load()
    data.busy.value = false
    return worked
  }

  return { run }
}

/** A reload by hand, and what a person can do with one that is open. */
function reloadCharges(state: ReloadState) {
  const { t } = useI18n()
  const dialog = useDialog()
  const { success, info } = useNotification()

  function credited(outcome: ReloadCharge): void {
    if (outcome.state !== 'paid') return
    success(
      t('limitReached.reload.done', {
        amount: formatEuros(outcome.credit_eur ?? outcome.amount_eur),
      })
    )
  }

  /** Reloads the stored amount once, after the person confirmed it. */
  async function reloadNow(): Promise<void> {
    const amount = state.settings.value?.amount_eur
    if (amount == null || state.busy.value) return
    const shown = formatEuros(amount, true)
    const confirmed = await dialog.confirm({
      title: t('billing.reloadNow.confirmTitle', { amount: shown }),
      message: state.cardLabel.value
        ? t('billing.reloadNow.confirmCard', { amount: shown, card: state.cardLabel.value })
        : t('billing.reloadNow.confirmInvoice', { amount: shown }),
      confirmText: t('billing.reloadNow.button', { amount: shown }),
    })
    if (confirmed) await state.run(() => subscriptionApi.reloadNow(amount), credited)
  }

  /** Asks how the open reload stands, and charges it once more while it is open. */
  async function retry(): Promise<void> {
    const open = state.settings.value
    if (!open || open.reload_amount_eur === null) return
    const amount = open.reload_amount_eur
    await state.run(() => subscriptionApi.retryReload(amount, open.reload_id), credited)
  }

  /** Ends the open reload: its invoice is taken back. One that was paid meanwhile is credited. */
  async function cancel(): Promise<void> {
    const open = state.settings.value
    if (!open || open.state === 'none' || state.busy.value) return
    const confirmed = await dialog.confirm({
      title: t('billing.open.endTitle'),
      message: t('billing.open.endBody'),
      confirmText: t('billing.open.end'),
      danger: true,
    })
    if (!confirmed) return
    await state.run(
      () => subscriptionApi.cancelReload(open.reload_id),
      (outcome) => (outcome.state === 'paid' ? credited(outcome) : info(t('billing.open.ended')))
    )
  }

  return { reloadNow, retry, cancel }
}

/** The automatic reload and its amount: both are the person's consent to a charge. */
function autoReloadChoice(state: ReloadState) {
  const { t } = useI18n()
  const dialog = useDialog()
  const { success, info } = useNotification()

  let recheck: ReturnType<typeof setTimeout> | null = null
  onUnmounted(() => {
    if (recheck) clearTimeout(recheck)
  })

  /** The consent dialog of the automatic reload. True when the person agreed. */
  function agreed(amount: number): Promise<boolean> {
    const shown = formatEuros(amount, true)
    return dialog.confirm({
      title: t('billing.auto.consentTitle'),
      message: t('billing.auto.consentBody', {
        amount: shown,
        trigger: state.limits.value.trigger,
        cap: state.limits.value.cap,
        card: state.cardLabel.value ?? t('billing.card.saved'),
      }),
      acknowledge: t('billing.auto.consentBox', { amount: shown }),
      confirmText: t('billing.auto.consentButton'),
    })
  }

  /** Switches the automatic reload on, for `amount`, or off. On needs the person's consent. */
  async function setAuto(on: boolean, amount: number | null): Promise<void> {
    if (state.busy.value) return
    if (!on) {
      await state.run(
        () => subscriptionApi.saveReload({ auto: false }),
        () => info(t('billing.auto.switchedOff'))
      )
      return
    }
    if (amount === null || !(await agreed(amount))) return
    const saved = await state.run(
      () => subscriptionApi.saveReload({ amountEur: amount, auto: true }),
      () => success(t('billing.auto.switchedOn', { amount: formatEuros(amount, true) }))
    )
    if (saved) lookAgainWhenLow()
  }

  /** Stores another reload amount. While the automatic reload is on, that is a new consent. */
  async function saveAmount(amount: number): Promise<void> {
    if (state.busy.value) return
    if (state.settings.value?.auto && !(await agreed(amount))) return
    const saved = await state.run(
      () => subscriptionApi.saveReload({ amountEur: amount }),
      () => success(t('billing.auto.amountSaved', { amount: formatEuros(amount, true) }))
    )
    if (saved) lookAgainWhenLow()
  }

  /**
   * The server checks the budget right after the person agreed to the
   * automatic reload, in the background. Where the budget is low enough for
   * a reload, the page reads the server once more a moment later, so the
   * reload that was just started shows without a refresh.
   */
  function lookAgainWhenLow(): void {
    const loaded = state.settings.value
    const left = Number(state.budget.value?.remaining ?? Number.POSITIVE_INFINITY)
    if (!loaded?.auto || loaded.state !== 'none' || left > loaded.limits.trigger_eur) return
    if (recheck) clearTimeout(recheck)
    recheck = setTimeout(() => {
      recheck = null
      if (!state.busy.value) void state.load()
    }, RECHECK_AFTER_MS)
  }

  return { setAuto, saveAmount }
}

/** The ways out of the page: an invoice, and the customer portal of the payment provider. */
function reloadLinks(state: ReloadState) {
  const { t } = useI18n()
  const { error: notifyError } = useNotification()

  /**
   * Opens the invoice of a reload in a new tab. The tab is opened with the
   * click, before the address is known, so a browser does not block it.
   */
  async function openInvoice(reloadId: number): Promise<void> {
    const tab = window.open('about:blank', '_blank')
    try {
      const url = await subscriptionApi.getReloadInvoiceUrl(reloadId)
      if (tab) {
        tab.opener = null
        tab.location.replace(url)
      } else {
        window.location.href = url
      }
    } catch {
      tab?.close()
      notifyError(t('billing.history.invoiceFailed'))
    }
  }

  /** Sends the person to the customer portal of the payment provider: card, address, invoices. */
  async function openPortal(): Promise<void> {
    if (state.busy.value) return
    state.busy.value = true
    try {
      window.location.href = (await subscriptionApi.createPortalSession()).url
    } catch {
      state.error.value = t('billing.errors.portal')
      state.busy.value = false
    }
  }

  return { openInvoice, openPortal }
}

/** A card network as people write it: "Visa", "Mastercard", "American Express". */
function brandName(brand: string | null): string {
  const names: Record<string, string> = {
    visa: 'Visa',
    mastercard: 'Mastercard',
    amex: 'American Express',
    discover: 'Discover',
    diners: 'Diners Club',
    jcb: 'JCB',
    unionpay: 'UnionPay',
    cartes_bancaires: 'Cartes Bancaires',
  }
  if (!brand) return ''
  return names[brand] ?? brand.charAt(0).toUpperCase() + brand.slice(1)
}
