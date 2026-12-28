import { useI18n } from 'vue-i18n'
import { canBuyPlan } from '@/composables/usePartnerPlan'
import { ApiError } from '@/services/api/httpClient'
import type { AddSourcesResult } from '@/services/api/projectsApi'
import { useAuthStore } from '@/stores/auth'
import { useConfigStore } from '@/stores/config'
import { isTopLevel } from '@/utils/accountLevels'

const LIMIT_USED_UP = 'rate_limited'
const MINUTE_S = 60

const BY_CODE = new Map([
  ['project_full', 'projects.files.errorLimit'],
  ['storage_full', 'projects.files.errorStorage'],
  ['text_too_long', 'projects.files.errorTextTooLong'],
  ['budget_used_up', 'projects.files.errorBudget'],
])

const BY_STATUS = new Map([
  [413, 'projects.files.errorTooLarge'],
  [422, 'projects.files.errorInvalid'],
  // A server that is older than this page does not say which of the two it is.
  [429, 'projects.files.errorLimitOrBudget'],
])

const FILE_CODES = ['type_refused', 'too_large', 'empty', 'storage_full']

/** The sentences for a limit that never frees by itself, by what is left to do about it. */
const FOR_GOOD = {
  plan: {
    request: 'projects.files.errorReadLimit',
    file: 'projects.files.refused.rate_limited',
  },
  ask: {
    request: 'projects.files.errorReadLimitAsk',
    file: 'projects.files.refused.rate_limited_ask',
  },
  none: {
    request: 'projects.files.errorReadLimitOnly',
    file: 'projects.files.refused.rate_limited_only',
  },
}

/**
 * What is left to do about a limit that never frees by itself: `plan` where
 * a larger plan can be bought, `ask` where the server sells none and the
 * person who runs it decides, `none` where the page can name no step (a
 * partner sets the plan, it is the largest one, or the app is on a server
 * it cannot buy from).
 */
function wayOut(): keyof typeof FOR_GOOD {
  if (!useConfigStore().billing.enabled) return 'ask'
  return canBuyPlan() && !isTopLevel(useAuthStore().userLevel) ? 'plan' : 'none'
}

/**
 * Why a project did not take or read a file, a link or a text, in the
 * person's language. The server's English sentence is never shown.
 */
export function useSourceRefusal() {
  const { t, locale } = useI18n()

  /**
   * When a used-up limit frees again, in the reader's own time like every
   * date of the project page. The minute after it does, so nobody who tries
   * at the time they read is turned away once more. Null when it never
   * frees by itself.
   */
  function freeAgain(resetAt: unknown): string | null {
    if (typeof resetAt !== 'number' || !Number.isFinite(resetAt) || resetAt <= 0) return null
    const minute = (Math.floor(resetAt / MINUTE_S) + 1) * MINUTE_S
    return new Date(minute * 1000).toLocaleString(locale.value, {
      dateStyle: 'medium',
      timeStyle: 'short',
    })
  }

  /** A refused request. Without a known reason it says `otherwise`. */
  function ofRequest(error: unknown, otherwise: string): string {
    if (!(error instanceof ApiError)) return t(otherwise)
    if (error.code === LIMIT_USED_UP) {
      const date = freeAgain(error.details?.resetAt)
      return date
        ? t('projects.files.errorReadLimitUntil', { date })
        : t(FOR_GOOD[wayOut()].request)
    }
    return t(BY_CODE.get(error.code ?? '') ?? BY_STATUS.get(error.status) ?? otherwise)
  }

  /** One refused file of an upload that took the others. */
  function ofFile(failure: AddSourcesResult['errors'][number]): string {
    const name = failure.filename
    return sentenceOfFile(failure, name).replace(/^\s*:\s*/, '')
  }

  function sentenceOfFile(failure: AddSourcesResult['errors'][number], name: string): string {
    if (failure.code === LIMIT_USED_UP) {
      const date = freeAgain(failure.resetAt)
      return date
        ? t('projects.files.refused.rate_limited_until', { name, date })
        : t(FOR_GOOD[wayOut()].file, { name })
    }
    const code = FILE_CODES.find((known) => known === failure.code) ?? 'failed'
    return t(`projects.files.refused.${code}`, { name })
  }

  return { ofRequest, ofFile }
}

/**
 * Whether a refusal is about the account's limit or budget. Its sentence
 * names a date or a step, so the page shows it longer than a short one.
 */
export function isAboutLimit(refusal: unknown): boolean {
  if (refusal instanceof ApiError) return refusal.status === 429
  return (
    typeof refusal === 'object' &&
    refusal !== null &&
    'code' in refusal &&
    refusal.code === LIMIT_USED_UP
  )
}

export type SourceRefusal = ReturnType<typeof useSourceRefusal>
