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
 * A reload by hand, another try of a declined one, and every change of the
 * automated reload are confirmed in a dialog first. Asking how an open
 * reload stands ("I have paid", "Check again") is not: the server settles
 * the invoice the person already started, and charges nothing for one that
 * is paid or closed. Switching the automated reload on, or changing one of
 * its numbers while it is on, is the person's consent to be charged
 * without a click: the dialog names the amount, the budget left at which
 * it starts and how often a month, and has a box to tick.
 */
import { computed, onMounted, onUnmounted, ref } from 'vue'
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
  type ReloadNumbers,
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
  RELOAD_TRIGGER_INVALID: 'billing.errors.numbers',
  RELOAD_MAX_PER_PERIOD_INVALID: 'billing.errors.numbers',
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
    stale: state.stale,
    busy: state.busy,
    charging: state.charging,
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
  /** A later read failed: the page still shows what an earlier one answered. */
  const stale = ref(false)
  const busy = ref(false)
  /** The call that runs is one that charges, so its button shows it. */
  const charging = ref(false)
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
    }
  })

  /** Counts the reads, so an answer that arrives after a later one was asked for is dropped. */
  let reads = 0

  /** Reads the budget and the reload settings. Without them the page has nothing to show. */
  async function load(): Promise<void> {
    const read = ++reads
    try {
      const [loadedSettings, loadedBudget] = await Promise.all([
        subscriptionApi.getReload(),
        subscriptionApi.getBudget(),
      ])
      if (read !== reads) return
      settings.value = loadedSettings
      budget.value = loadedBudget
      loadFailed.value = false
      stale.value = false
    } catch {
      if (read !== reads) return
      loadFailed.value = settings.value === null
      stale.value = settings.value !== null
    } finally {
      if (read === reads) loading.value = false
    }
    if (settings.value?.seat_budget) await loadRecords(read)
  }

  /** The saved method and the reloads so far. The page works without either. */
  async function loadRecords(read: number): Promise<void> {
    const paidByCard = settings.value?.payer === 'stripe'
    const [loadedCard, loadedHistory] = await Promise.allSettled([
      paidByCard ? subscriptionApi.getReloadCard() : Promise.resolve(null),
      subscriptionApi.getReloadHistory(),
    ])
    if (read !== reads) return
    // A question the provider did not answer is an unknown card, not a missing one.
    card.value = loadedCard.status === 'fulfilled' ? loadedCard.value : { known: false, card: null }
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
    stale,
    busy,
    charging,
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

/** What a charge will do, and what it did, in words. */
function chargeWords(state: ReloadState) {
  const { t } = useI18n()
  const { success, error: notifyError } = useNotification()

  /** Tells the person what a charge did. True when there was something to tell. */
  function told(outcome: ReloadCharge): boolean {
    if (outcome.state === 'paid') {
      success(
        t('limitReached.reload.done', {
          amount: formatEuros(outcome.credit_eur ?? outcome.amount_eur),
        })
      )
      return true
    }
    // Paid and not credited: the one end of a reload that needs a person to put it right.
    if (outcome.state === 'none' && outcome.error_code === 'paid_not_credited') {
      notifyError(t('billing.open.paidNotCredited'))
      return true
    }
    return false
  }

  /**
   * What a charge of the amount `shown` does. A running subscription is
   * charged on its saved method, also while the page could not read which
   * one that is. Without one the reload is an invoice the person pays.
   */
  function chargeMessage(shown: string): string {
    const saved = state.card.value
    const noMethod = saved?.known === true && saved.card === null
    if (state.settings.value?.payer !== 'stripe' || noMethod) {
      return t('billing.reloadNow.confirmInvoice', { amount: shown })
    }
    return t('billing.reloadNow.confirmCard', {
      amount: shown,
      card: state.cardLabel.value ?? t('billing.card.saved'),
    })
  }

  return { told, chargeMessage }
}

/** A reload by hand, and what a person can do with one that is open. */
function reloadCharges(state: ReloadState) {
  const { t } = useI18n()
  const dialog = useDialog()
  const { info } = useNotification()
  const { told, chargeMessage } = chargeWords(state)

  /** Runs a call that charges, and says so while it runs. */
  async function charge(call: () => Promise<ReloadCharge>): Promise<void> {
    state.charging.value = true
    await state.run(call, told)
    state.charging.value = false
  }

  /** Reloads the stored amount once, after the person confirmed it. */
  async function reloadNow(): Promise<void> {
    const amount = state.settings.value?.amount_eur
    if (amount == null || state.busy.value) return
    const shown = formatEuros(amount, true)
    const confirmed = await dialog.confirm({
      title: t('billing.reloadNow.confirmTitle', { amount: shown }),
      message: chargeMessage(shown),
      confirmText: t('billing.reloadNow.button', { amount: shown }),
    })
    if (confirmed) await charge(() => subscriptionApi.reloadNow(amount))
  }

  /**
   * Asks how the open reload stands, and settles it while it is open. A
   * reload whose charge was declined is charged again, so that try is
   * confirmed like a new reload.
   */
  async function retry(): Promise<void> {
    const open = state.settings.value
    if (!open || open.reload_amount_eur === null || state.busy.value) return
    const amount = open.reload_amount_eur
    if (open.state === 'failed') {
      const shown = formatEuros(amount, true)
      const confirmed = await dialog.confirm({
        title: t('billing.open.retryTitle', { amount: shown }),
        message: chargeMessage(shown),
        confirmText: t('billing.open.tryAgain'),
      })
      if (!confirmed) return
    }
    await charge(() => subscriptionApi.retryReload(amount, open.reload_id))
  }

  /**
   * Ends the open reload: its invoice is taken back. One that was paid meanwhile is credited.
   * The server switches the automated reload off with it, so nothing is charged again
   * without the person; the dialog and the notice say so when it was on.
   */
  async function cancel(): Promise<void> {
    const open = state.settings.value
    if (!open || open.state === 'none' || state.busy.value) return
    const automated = open.auto
    const confirmed = await dialog.confirm({
      title: t('billing.open.endTitle'),
      message: t(automated ? 'billing.open.endBodyAuto' : 'billing.open.endBody'),
      confirmText: t('billing.open.end'),
      danger: true,
    })
    if (!confirmed) return
    const answer: { ended?: boolean } = {}
    await state.run(
      () => subscriptionApi.cancelReload(open.reload_id),
      (outcome) => {
        // Only a reload that is gone was ended. One that is still open says so itself.
        if (!told(outcome)) answer.ended = outcome.state === 'none'
      }
    )
    if (undefined === answer.ended) return
    // The page holds what the server stores by now.
    const switchedOff = automated && false === state.settings.value?.auto
    const ended = switchedOff ? 'billing.open.endedAutoOff' : 'billing.open.ended'
    info(t(answer.ended ? ended : 'billing.open.notEnded'))
  }

  return { reloadNow, retry, cancel }
}

/** Reads the server once more after a consent, where a reload may have started. */
function recheckWhenLow(state: ReloadState) {
  let recheck: ReturnType<typeof setTimeout> | null = null
  onUnmounted(() => {
    if (recheck) clearTimeout(recheck)
  })

  /**
   * The server checks the budget right after the person agreed to the
   * automated reload, in the background. Where the budget is low enough for
   * a reload, the page reads the server once more a moment later, so the
   * reload that was just started shows without a refresh.
   */
  return function lookAgainWhenLow(): void {
    const loaded = state.settings.value
    const left = Number(state.budget.value?.remaining ?? Number.POSITIVE_INFINITY)
    if (!loaded?.auto || loaded.state !== 'none' || left > loaded.trigger_eur) return
    if (recheck) clearTimeout(recheck)
    recheck = setTimeout(() => {
      recheck = null
      if (!state.busy.value) void state.load()
    }, RECHECK_AFTER_MS)
  }
}

/** The automated reload and its numbers: all of them are the person's consent to a charge. */
function autoReloadChoice(state: ReloadState) {
  const { t } = useI18n()
  const dialog = useDialog()
  const { success, info } = useNotification()
  const lookAgainWhenLow = recheckWhenLow(state)

  /**
   * The consent dialog of the automated reload: for switching it on, or for
   * other numbers while it is on. It names the rule the call stores. A
   * number the call leaves out is one the server keeps (a line that is no
   * whole euro), so the dialog names the one the page was given. True when
   * the person agreed.
   */
  function agreed(numbers: ReloadNumbers, change = false): Promise<boolean> {
    const stored = state.settings.value
    const amount = formatEuros(numbers.amountEur ?? stored?.amount_eur ?? 0, true)
    const trigger = numbers.triggerEur ?? stored?.trigger_eur ?? 0
    return dialog.confirm({
      title: t(change ? 'billing.auto.changeTitle' : 'billing.auto.consentTitle'),
      message: t('billing.auto.consentBody', {
        amount,
        trigger: formatEuros(trigger, Number.isInteger(trigger)),
        cap: numbers.maxPerPeriod ?? stored?.cap ?? 0,
        card: state.cardLabel.value ?? t('billing.card.saved'),
      }),
      acknowledge: t('billing.auto.consentBox', { amount }),
      confirmText: t(change ? 'billing.auto.changeButton' : 'billing.auto.consentButton'),
    })
  }

  /** Switches the automated reload on, with these numbers, or off. On needs the person's consent. */
  async function setAuto(on: boolean, numbers: ReloadNumbers | null): Promise<void> {
    if (state.busy.value) return
    if (!on) {
      await state.run(
        () => subscriptionApi.saveReload({ auto: false }),
        () => info(t('billing.auto.switchedOff'))
      )
      return
    }
    if (numbers?.amountEur === undefined || !(await agreed(numbers))) return
    const amount = formatEuros(numbers.amountEur, true)
    const saved = await state.run(
      () => subscriptionApi.saveReload({ ...numbers, auto: true }),
      () => success(t('billing.auto.switchedOn', { amount }))
    )
    if (saved) lookAgainWhenLow()
  }

  /**
   * Stores other numbers. While the automated reload is on, that is a new
   * consent. While the page shows it as off, the call says so: numbers
   * nobody confirmed in a dialog never become a rule that charges, also
   * when another tab switched it on in the meantime.
   */
  async function saveNumbers(numbers: ReloadNumbers): Promise<void> {
    if (state.busy.value) return
    const on = state.settings.value?.auto === true
    if (on && !(await agreed(numbers, true))) return
    const saved = await state.run(
      () => subscriptionApi.saveReload(on ? numbers : { ...numbers, auto: false }),
      () => success(t('billing.auto.saved'))
    )
    if (saved) lookAgainWhenLow()
  }

  return { setAuto, saveNumbers }
}

/** The ways out of the page: an invoice, and the customer portal of the payment provider. */
function reloadLinks(state: ReloadState) {
  const { t } = useI18n()
  const { error: notifyError } = useNotification()

  // Back from the portal a browser may show the page as it was left: busy. It reads again instead.
  function onShown(event: PageTransitionEvent): void {
    if (!event.persisted) return
    state.busy.value = false
    void state.load()
  }
  onMounted(() => window.addEventListener('pageshow', onShown))
  onUnmounted(() => window.removeEventListener('pageshow', onShown))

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
