/**
 * How an account was created, as `GET /api/v1/admin/users` reports it and
 * takes it as `?origin=` (`App\Model\AccountOrigin`). Kept apart from
 * `adminApi` so a test that mocks the API still renders the list.
 */
export const ACCOUNT_ORIGINS = [
  'signup',
  'admin',
  'setup',
  'oidc',
  'partner',
  'provisioned',
  'channel',
  'system',
  'unknown',
] as const

export type AccountOrigin = (typeof ACCOUNT_ORIGINS)[number]

/** The reference of an origin the server estimated for an older account. */
export const ESTIMATED_ORIGIN_REF = 'backfill'

/**
 * References with a translated name, per origin. Any other reference (an
 * issuer, a partner's slug, an integration this build does not know) is
 * shown as it is.
 */
export const NAMED_ORIGIN_REFS: Partial<Record<AccountOrigin, readonly string[]>> = {
  signup: ['email', 'code', 'google', 'github', 'apple', 'checkout'],
  setup: ['wizard', 'bootstrap'],
  provisioned: ['nextcloud', 'owncloud', 'opencloud'],
  channel: ['guest', 'email', 'whatsapp'],
  system: ['fixture'],
}

export function isAccountOrigin(value: unknown): value is AccountOrigin {
  return typeof value === 'string' && (ACCOUNT_ORIGINS as readonly string[]).includes(value)
}
