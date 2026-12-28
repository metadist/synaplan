import { useI18n } from 'vue-i18n'
import { useDateFormat } from '@/composables/useDateFormat'
import { ApiError } from '@/services/api/httpClient'
import type { AddSourcesResult } from '@/services/api/projectsApi'

const LIMIT_USED_UP = 'rate_limited'

const BY_CODE = new Map([
  ['project_full', 'projects.files.errorLimit'],
  ['storage_full', 'projects.files.errorStorage'],
  ['text_too_long', 'projects.files.errorTextTooLong'],
  ['budget_used_up', 'projects.files.errorBudget'],
  [LIMIT_USED_UP, 'projects.files.errorReadLimit'],
])

const BY_STATUS = new Map([
  [413, 'projects.files.errorTooLarge'],
  [422, 'projects.files.errorInvalid'],
  // A server that is older than this page does not say which of the two it is.
  [429, 'projects.files.errorLimitOrBudget'],
])

const FILE_CODES = ['type_refused', 'too_large', 'empty', LIMIT_USED_UP, 'storage_full']

/**
 * Why a project did not take or read a file, a link or a text, in the
 * person's language. The server's English sentence is never shown.
 */
export function useSourceRefusal() {
  const { t } = useI18n()
  const { formatDateTime } = useDateFormat()

  /** When a used-up limit frees again. Null when it never does by itself. */
  function freeAgain(code: string | undefined, resetAt: unknown): string | null {
    if (code !== LIMIT_USED_UP || typeof resetAt !== 'number') return null
    return formatDateTime(new Date(resetAt * 1000))
  }

  /** A refused request. Without a known reason it says `otherwise`. */
  function ofRequest(error: unknown, otherwise: string): string {
    if (!(error instanceof ApiError)) return t(otherwise)
    const date = freeAgain(error.code, error.details?.resetAt)
    if (date) return t('projects.files.errorReadLimitUntil', { date })
    return t(BY_CODE.get(error.code ?? '') ?? BY_STATUS.get(error.status) ?? otherwise)
  }

  /** One refused file of an upload that took the others. */
  function ofFile(failure: AddSourcesResult['errors'][number]): string {
    const name = failure.filename
    const date = freeAgain(failure.code, failure.resetAt)
    const code = FILE_CODES.find((known) => known === failure.code) ?? 'failed'
    const text = date
      ? t('projects.files.refused.rate_limited_until', { name, date })
      : t(`projects.files.refused.${code}`, { name })
    return text.replace(/^\s*:\s*/, '')
  }

  return { ofRequest, ofFile }
}

export type SourceRefusal = ReturnType<typeof useSourceRefusal>
