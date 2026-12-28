import { ApiError } from '@/services/api/httpClient'

const BY_CODE = new Map([
  ['project_full', 'projects.files.errorLimit'],
  ['storage_full', 'projects.files.errorStorage'],
  ['text_too_long', 'projects.files.errorTextTooLong'],
])

const BY_STATUS = new Map([
  [413, 'projects.files.errorTooLarge'],
  [422, 'projects.files.errorInvalid'],
  [429, 'projects.files.errorRate'],
])

/**
 * Why a project did not take files, a link or a text, as a text key: the
 * sentence of the server is English and never shown. Without a reason the
 * app knows it is `otherwise`, which says what did not happen.
 */
export function sourceRefusalKey(error: unknown, otherwise: string): string {
  if (!(error instanceof ApiError)) return otherwise
  return BY_CODE.get(error.code ?? '') ?? BY_STATUS.get(error.status) ?? otherwise
}
