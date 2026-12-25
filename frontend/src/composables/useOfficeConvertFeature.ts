import { getConfigSync } from '@/services/api/httpClient'

/**
 * Office convert-to feature flag (`features.officeConvertEnabled`, from
 * OFFICE_CONVERT_URL). Off by default so office thumbnails, PDF export,
 * preview and combine stay hidden until the operator starts the Collabora
 * sidecar.
 *
 * Lives here instead of stores/config.ts on purpose: that store holds the
 * runtime config itself, and a feature flag only reads it.
 *
 * getConfigSync() reads a reactive ref, so calls inside computed() or template
 * expressions re-evaluate when the runtime config loads.
 */
export function isOfficeConvertEnabled(): boolean {
  return getConfigSync().features?.officeConvertEnabled === true
}
