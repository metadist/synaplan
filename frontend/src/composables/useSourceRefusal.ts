import { useFileRefusal } from '@/composables/useFileRefusal'
import { ApiError } from '@/services/api/httpClient'

const BY_CODE = new Map([
  ['project_full', 'projects.files.errorLimit'],
  ['text_too_long', 'projects.files.errorTextTooLong'],
])

const BY_STATUS = new Map([
  [413, 'projects.files.errorTooLarge'],
  [422, 'projects.files.errorInvalid'],
])

/** The reason only a project has, or `otherwise`. */
function reasonOf(error: unknown, otherwise: string): string {
  if (!(error instanceof ApiError)) return otherwise
  return BY_CODE.get(error.code ?? '') ?? BY_STATUS.get(error.status) ?? otherwise
}

/**
 * Why a project did not take or read a file, a link or a text: the reasons
 * every file can have, and those of a project.
 */
export function useSourceRefusal() {
  const files = useFileRefusal()

  return {
    ofRequest: (error: unknown, otherwise: string) =>
      files.ofRequest(error, reasonOf(error, otherwise)),
    sayRequest: (error: unknown, otherwise: string) =>
      files.sayRequest(error, reasonOf(error, otherwise)),
    sayFiles: files.sayFiles,
  }
}

export type SourceRefusal = ReturnType<typeof useSourceRefusal>
