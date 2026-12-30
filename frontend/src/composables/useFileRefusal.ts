import { useI18n } from 'vue-i18n'
import { useNotification } from '@/composables/useNotification'
import { canBuyPlan } from '@/composables/usePartnerPlan'
import { ApiError } from '@/services/api/httpClient'
import { UploadFailedError } from '@/services/filesService'
import { useAuthStore } from '@/stores/auth'
import { useConfigStore } from '@/stores/config'
import { isTopLevel } from '@/utils/accountLevels'
import { formatFileSize } from '@/utils/messageFileDisplay'

const LIMIT_USED_UP = 'rate_limited'
const STORAGE_FULL = 'storage_full'
const BUDGET_USED_UP = 'budget_used_up'
/** Somebody, or a worker, is reading the file already. */
const ALREADY_READING = 'already_reading'
const TOO_LARGE = 'too_large'
/** Every other code is one this page does not know: the file could not be added. */
const FILE_CODES = new Set([LIMIT_USED_UP, STORAGE_FULL, 'type_refused', TOO_LARGE, 'empty'])
const UNKNOWN = 'failed'
/** The HTTP status of a request whose body is larger than a server in front takes. */
const BODY_TOO_LARGE = 413
const MINUTE_S = 60
/** A sentence about the limit names a date or a step, so it stays longer than a short one. */
const LIMIT_TOAST_MS = 10000
/** One sentence names this many files; the rest are counted in it. */
const FILES_NAMED = 3

/** A file the server did not take, with the code that says why. */
export interface RefusedFile {
  filename: string
  code?: string
  /** Unix time at which a used-up limit frees again. */
  resetAt?: number
  /** The most bytes one file may have, where the server said it. */
  maxSize?: number
}

/** A stored file, with the code that says why it could not be read or found by the AI. */
export interface UnreadFile {
  filename: string
  status?: string
  code?: string | null
}

/**
 * What is left to do about a limit or a storage that never frees by itself:
 * `plan` where a larger plan can be bought, `ask` where the server sells none
 * and the person who runs it decides, `only` where the page can name no step
 * (a partner sets the plan, it is the largest one, or the app is on a server
 * it cannot buy from).
 */
function wayOut(): 'plan' | 'ask' | 'only' {
  if (!useConfigStore().billing.enabled) return 'ask'
  return canBuyPlan() && !isTopLevel(useAuthStore().userLevel) ? 'plan' : 'only'
}

/**
 * When a used-up limit frees again, in the reader's own time. The minute
 * after it does, so nobody who tries at the time they read is turned away
 * once more. Null when it never frees by itself.
 */
function freeAgain(resetAt: unknown, locale: string): string | null {
  if (typeof resetAt !== 'number' || !Number.isFinite(resetAt) || resetAt <= 0) return null
  const minute = (Math.floor(resetAt / MINUTE_S) + 1) * MINUTE_S
  return new Date(minute * 1000).toLocaleString(locale, {
    dateStyle: 'medium',
    timeStyle: 'short',
  })
}

/**
 * Why a file was not taken or read, in the person's language: for the Files
 * page, the chat and the projects alike. The server's English sentence is
 * never shown.
 */
export function useFileRefusal() {
  const { t, te, locale } = useI18n()
  const { error: showError } = useNotification()

  function storageFull(): string {
    return t(`files.refusal.storage.${wayOut()}`)
  }

  /** Why a request was refused. Without a reason this page knows it says `otherwise`. */
  function ofRequest(error: unknown, otherwise: string): string {
    if (!(error instanceof ApiError)) return t(otherwise)
    if (error.code === LIMIT_USED_UP) {
      const date = freeAgain(error.details?.resetAt, locale.value)
      return date ? t('files.refusal.limit.until', { date }) : t(`files.refusal.limit.${wayOut()}`)
    }
    if (error.code === STORAGE_FULL) return storageFull()
    if (error.code === BUDGET_USED_UP) return t('files.refusal.budget')
    if (error.code === ALREADY_READING) return t('files.refusal.reading')
    // A server that is older than this page does not say which of the two it is.
    if (error.status === 429) return t('files.refusal.limitOrBudget')
    return ofStored(error.code) ?? t(otherwise)
  }

  /** Why a file of the list could not be read, or null for a reason this page does not know. */
  function ofStored(failure: string | null | undefined): string | null {
    if (failure === STORAGE_FULL) return storageFull()
    const key = `files.failure.${failure}`
    return failure && te(key) ? t(key) : null
  }

  function namesOf(files: RefusedFile[]): string {
    const names = files.map((file) => file.filename)
    const named = names.slice(0, FILES_NAMED).join(', ')
    const more = names.length - FILES_NAMED
    return more > 0 ? t('files.refusal.names', { names: named, n: more }, more) : named
  }

  /** The sentence for files that were all refused for the reason `code`. */
  function ofSameReason(code: string, files: RefusedFile[]): string {
    const { resetAt, maxSize } = files[0]
    const name = namesOf(files)
    if (code === LIMIT_USED_UP) {
      const date = freeAgain(resetAt, locale.value)
      return date
        ? t('files.refusal.file.limit.until', { name, date })
        : t(`files.refusal.file.limit.${wayOut()}`, { name })
    }
    if (code === STORAGE_FULL) return t(`files.refusal.file.storage.${wayOut()}`, { name })
    if (code === TOO_LARGE && maxSize) {
      const max = formatFileSize(maxSize)
      return t('files.refusal.file.too_large_max', { name, max }, files.length)
    }
    return t(`files.refusal.file.${code}`, { name }, files.length)
  }

  function say(sentence: string, aboutLimit: boolean): void {
    if (aboutLimit) showError(sentence, LIMIT_TOAST_MS)
    else showError(sentence)
  }

  function sayRequest(error: unknown, otherwise: string): void {
    say(ofRequest(error, otherwise), isAboutLimit(error))
  }

  /** One sentence for each reason, in the order the reasons came up. */
  function sayFiles(refused: RefusedFile[]): void {
    const byReason = new Map<string, RefusedFile[]>()
    for (const file of refused) {
      const code = file.code && FILE_CODES.has(file.code) ? file.code : UNKNOWN
      byReason.set(code, [...(byReason.get(code) ?? []), file])
    }
    for (const [code, files] of byReason) say(ofSameReason(code, files), isAboutLimit(files[0]))
  }

  /**
   * A file the server stored but could not read (an encrypted mail, a silent
   * recording) still counts as uploaded: one sentence each says what is wrong.
   */
  function sayUnread(files: UnreadFile[]): void {
    for (const { filename, status, code } of files) {
      if (status !== 'error' && !code) continue
      const reason = ofStored(code)
      say(
        reason ? `${filename}: ${reason}` : t('fileSelection.readFailed', { name: filename }),
        false
      )
    }
  }

  return { ofRequest, ofStored, storageFull, namesOf, sayRequest, sayFiles, sayUnread }
}

/**
 * {@link useFileRefusal} for the places that send files themselves: the Files
 * page, the chat and the file picker. It adds what to say when the request of
 * one file is refused and when a transfer breaks off.
 */
export function useUploadRefusal() {
  const { t } = useI18n()
  const refusal = useFileRefusal()

  /**
   * Why the upload of one file was refused, naming it. `files` holds the file
   * the request carried and, where its reason refuses them as well, the files
   * that were to follow it: nobody has to guess which ones are not there.
   */
  function sayUpload(error: unknown, files: { name: string }[]): void {
    const api = error instanceof ApiError ? error : undefined
    // Above the limit of a proxy the body never reaches the server, which could name the code.
    const code = api?.status === BODY_TOO_LARGE ? TOO_LARGE : api?.code
    const known = code !== undefined && FILE_CODES.has(code)
    // The budget, or a limit an older server does not name: a sentence about the account.
    if (api && !known && (code === BUDGET_USED_UP || api.status === 429)) {
      return refusal.sayRequest(api, 'files.refusal.limitOrBudget')
    }
    const resetAt = typeof api?.details?.resetAt === 'number' ? api.details.resetAt : undefined
    refusal.sayFiles(files.map(({ name }) => ({ filename: name, code, resetAt })))
  }

  /**
   * Why a transfer broke off before the server answered, for the files that
   * were on their way. The server's own words are never shown.
   */
  function ofTransfer(error: unknown, files: { name: string }[]): string {
    if (!(error instanceof UploadFailedError)) return t('fileSelection.uploadInterrupted')
    return t(`fileSelection.uploadFailed.${error.code}`, {
      filename: refusal.namesOf(files.map(({ name }) => ({ filename: name }))),
      percent: error.percentReached ?? 0,
      status: error.status ?? 0,
    })
  }

  return { ...refusal, sayUpload, ofTransfer }
}

export type FileRefusal = ReturnType<typeof useFileRefusal>

/**
 * Whether a refusal is about the account and not about the one file: its
 * limit, its budget or its storage. The next file is refused the same way.
 */
export function isAboutLimit(refusal: unknown): boolean {
  if (refusal instanceof ApiError && refusal.status === 429) return true
  return (
    typeof refusal === 'object' &&
    refusal !== null &&
    'code' in refusal &&
    (refusal.code === LIMIT_USED_UP || refusal.code === STORAGE_FULL)
  )
}
