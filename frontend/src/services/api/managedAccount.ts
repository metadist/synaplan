/**
 * A change to an account its sign-in manages (single sign-on) names that
 * account in this header, or the server refuses it with 409 and the code
 * `MANAGED_ACCOUNT` (`App\Service\Iam\ManagedAccountGuard`).
 */
export const CONFIRM_MANAGED_HEADER = 'X-Synaplan-Confirm-Managed'

export const MANAGED_ACCOUNT_ERROR = 'MANAGED_ACCOUNT'

/** The header that confirms the change for this account, or none. */
export function confirmManagedHeaders(userId?: number): Record<string, string> | undefined {
  return userId === undefined ? undefined : { [CONFIRM_MANAGED_HEADER]: String(userId) }
}
