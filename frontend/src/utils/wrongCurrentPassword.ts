import { ApiError } from '@/services/api/httpClient'

/**
 * Did the server refuse a password change because the current password was
 * wrong? It answers other refusals with 403 as well and sends no code for
 * this one, so the text decides.
 */
export function isWrongCurrentPassword(err: unknown): boolean {
  return (
    err instanceof ApiError && 403 === err.status && 'Current password is incorrect' === err.message
  )
}
