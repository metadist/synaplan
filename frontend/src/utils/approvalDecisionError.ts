import { ApiError } from '@/services/api/httpClient'

/**
 * What to say when an answer to an approval was not taken. The server answers
 * 404 for a request that waits no more, and trying again never helps there.
 */
export function approvalDecisionErrorKey(
  err: unknown
): 'approvals.notOpen' | 'approvals.decideFailed' {
  return err instanceof ApiError && err.status === 404
    ? 'approvals.notOpen'
    : 'approvals.decideFailed'
}
