import { readonly, ref } from 'vue'

/**
 * Where this browser keeps what somebody typed and did not send yet: one slot
 * per account and field, so nobody finds the text of another person who used
 * the same browser. Without an account (a guest) the slot names none.
 *
 * A session that expires keeps the drafts: the same person finds them again
 * after signing in. Signing out on purpose removes them ({@link forgetDrafts}).
 */

const PREFIX = 'synaplan_input_'
const OWNED = /^synaplan_input_u\d+_/
/** Answers to the questions of a chat run that were not sent, see `RunQuestions.vue`. */
export const RUN_ANSWERS_PREFIX = 'synaplan.runAnswers.'
/** The conversation that sets up a widget, see `WidgetAiSetupPanel.vue`. */
export const WIDGET_SETUP_PREFIX = 'synaplan-ai-setup-'

export const DRAFT_MAX_AGE_MS = 30 * 60 * 1000 // 30 minutes

const account = ref<number | null>(null)
const forgotten = ref(0)

/** The account that is signed in; null for a guest and after a session has ended. */
export const draftAccount = readonly(account)
/** Counts up when the person signs out: a field on screen has to let go of its text. */
export const draftsForgotten = readonly(forgotten)

/** Storage key of a draft. */
export function draftSlot(owner: number | null, name: string): string {
  return owner === null ? `${PREFIX}${name}` : `${PREFIX}u${owner}_${name}`
}

function removeKeys(storage: () => Storage, isMeant: (key: string) => boolean): void {
  try {
    const store = storage()
    const keys = Array.from({ length: store.length }, (_, index) => store.key(index))
    for (const key of keys) {
      if (key !== null && isMeant(key)) store.removeItem(key)
    }
  } catch {
    // A storage that refuses holds no drafts.
  }
}

function isTooOld(key: string): boolean {
  try {
    const { timestamp } = JSON.parse(localStorage.getItem(key) ?? '') as { timestamp?: unknown }
    return typeof timestamp !== 'number' || Date.now() - timestamp > DRAFT_MAX_AGE_MS
  } catch {
    return true
  }
}

/** What a guest typed goes with them into the account they sign in to. */
function adoptGuestDrafts(userId: number): void {
  removeKeys(
    () => localStorage,
    (key) => {
      if (!key.startsWith(PREFIX) || OWNED.test(key)) return false
      const own = draftSlot(userId, key.slice(PREFIX.length))
      const draft = localStorage.getItem(key)
      // Removed first: a full storage must not leave it for the next account.
      localStorage.removeItem(key)
      if (draft !== null && localStorage.getItem(own) === null) localStorage.setItem(own, draft)
      return false
    }
  )
}

/** The auth store says who is signed in, before anything on the page reacts to it. */
export function setDraftAccount(userId: number | null): void {
  if (userId !== null) {
    removeKeys(
      () => localStorage,
      (key) => key.startsWith(PREFIX) && isTooOld(key)
    )
    if (account.value === null) adoptGuestDrafts(userId)
  }
  account.value = userId
}

/** The person signs out: nothing they typed stays on the page or in the browser. */
export function forgetDrafts(): void {
  // First the fields: one that still held its text would store it again.
  forgotten.value++
  removeKeys(
    () => localStorage,
    (key) => key.startsWith(PREFIX)
  )
  removeKeys(
    () => sessionStorage,
    (key) => key.startsWith(RUN_ANSWERS_PREFIX) || key.startsWith(WIDGET_SETUP_PREFIX)
  )
}
