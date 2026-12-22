/**
 * The limit a turn ran into, as the limit dialog shows it. A new turn and a
 * continued answer read the same `error` event, so both build the notice here.
 */
import type { LimitCheckResult } from '@/composables/useLimitCheck'
import type { StreamUpdatePayload } from '@/types/chatStream'

export function limitTypeOf(data: StreamUpdatePayload): LimitCheckResult['limitType'] {
  return data.limit_type === 'hourly' ||
    data.limit_type === 'monthly' ||
    data.limit_type === 'lifetime'
    ? data.limit_type
    : 'lifetime'
}

export function isRateLimited(data: StreamUpdatePayload): boolean {
  return typeof data.error === 'string' && data.error.toLowerCase().includes('rate limit')
}

export function isBudgetExceeded(data: StreamUpdatePayload): boolean {
  return (
    data.code === 'COST_BUDGET_EXCEEDED' ||
    (data.limit_type === 'monthly' && data.topup_available === true)
  )
}

export function rateLimitNotice(data: StreamUpdatePayload, userLevel: string): LimitCheckResult {
  return {
    allowed: false,
    limitType: limitTypeOf(data),
    actionType: data.action_type || 'MESSAGES',
    used: data.used || 0,
    limit: data.limit || 0,
    remaining: data.remaining || 0,
    resetTime: data.reset_at || null,
    userLevel,
    phoneVerified: data.phone_verified || false,
  }
}

/** The monthly cost budget is spent: the dialog offers a one-time top-up. */
export function budgetNotice(data: StreamUpdatePayload, userLevel: string): LimitCheckResult {
  return {
    allowed: false,
    limitType: 'monthly',
    actionType: data.action_type || 'MESSAGES',
    used: Number(data.used) || 0,
    limit: Number(data.limit) || 0,
    remaining: Number(data.remaining) || 0,
    resetTime: null,
    userLevel,
    phoneVerified: data.phone_verified || false,
    topupAvailable: data.topup_available === true,
  }
}

/** The notice for a turn a limit refused, or null when the error is something else. */
export function limitNoticeOf(
  data: StreamUpdatePayload,
  userLevel: string
): LimitCheckResult | null {
  if (isRateLimited(data)) return rateLimitNotice(data, userLevel)
  if (isBudgetExceeded(data)) return budgetNotice(data, userLevel)
  return null
}
