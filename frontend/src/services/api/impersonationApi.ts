/**
 * Admin → user impersonation API client.
 *
 * Web: cookie-based — relies on `credentials: 'include'` so the backend can
 * both read the current admin tokens (to stash them) and set the new tokens for
 * the target user.
 *
 * App: no cookies. The admin's refresh token stays in secure storage, which is
 * the stash there. It travels in the body, and the answer carries one access
 * token that replaces the current one. The other user's refresh token never
 * exists, so whatever goes wrong the app falls back to the admin.
 */

import { z } from 'zod'

import {
  PostApiAdminImpersonateStartResponseSchema,
  PostApiAdminImpersonateStopResponseSchema,
} from '@/generated/api-schemas'
import { getApiBaseUrl } from '@/services/api/httpClient'
import {
  getNativeAccessToken,
  getNativeRefreshToken,
  setNativeTokens,
} from '@/services/api/nativeAuth'
import { isNativeApp } from '@/services/api/nativeRuntime'

export type ImpersonationStartResponse = z.infer<typeof PostApiAdminImpersonateStartResponseSchema>
export type ImpersonationStopResponse = z.infer<typeof PostApiAdminImpersonateStopResponseSchema>

export interface ImpersonationApiResult<T> {
  success: boolean
  data?: T
  /** Human-readable error message, ready to surface to the admin. */
  error?: string
  /** HTTP status, useful for distinguishing 403 (rule violation) from 5xx. */
  status?: number
}

async function readJsonError(response: Response): Promise<string | undefined> {
  try {
    const data = (await response.json()) as { error?: unknown; message?: unknown }
    if (typeof data?.error === 'string') return data.error
    if (typeof data?.message === 'string') return data.message
  } catch {
    // Empty body / non-JSON — fall through to a generic message.
  }
  return undefined
}

/** Both calls change the session, so neither is retried after a 401. */
function sendSwap(path: string): Promise<Response> {
  const url = `${getApiBaseUrl()}/api/v1/admin/impersonate/${path}`
  if (!isNativeApp()) {
    return fetch(url, { method: 'POST', credentials: 'include' })
  }
  return fetch(url, {
    method: 'POST',
    credentials: 'omit',
    headers: {
      'Content-Type': 'application/json',
      Authorization: `Bearer ${getNativeAccessToken() ?? ''}`,
    },
    body: JSON.stringify({ refreshToken: getNativeRefreshToken() }),
  })
}

/** App: use the access token of the answer from now on. False when it has none. */
async function adoptAccessToken(tokens: { accessToken: string } | undefined): Promise<boolean> {
  if (!isNativeApp()) {
    return true
  }
  if (!tokens?.accessToken) {
    return false
  }
  // The access token alone: the stored refresh token stays the admin's.
  await setNativeTokens({ accessToken: tokens.accessToken })
  return true
}

export const impersonationApi = {
  /**
   * Begin impersonating the given user. The browser will receive fresh session
   * cookies, the app a new access token; the caller is expected to refresh the auth store afterwards.
   */
  async start(userId: number): Promise<ImpersonationApiResult<ImpersonationStartResponse>> {
    try {
      const response = await sendSwap(encodeURIComponent(userId))

      if (!response.ok) {
        return {
          success: false,
          status: response.status,
          error:
            (await readJsonError(response)) ?? `Impersonation failed (HTTP ${response.status})`,
        }
      }

      const raw = await response.json()
      const data = PostApiAdminImpersonateStartResponseSchema.parse(raw)
      if (!(await adoptAccessToken(data.tokens))) {
        return { success: false, error: 'Impersonation failed (no token in the answer)' }
      }

      return { success: true, data, status: response.status }
    } catch (err) {
      return {
        success: false,
        error: err instanceof Error ? err.message : 'Network error while starting impersonation',
      }
    }
  },

  /**
   * Stop the active impersonation. Server-side this restores the stashed
   * admin cookies; client-side the caller must refresh auth state.
   */
  async stop(): Promise<ImpersonationApiResult<ImpersonationStopResponse>> {
    try {
      const response = await sendSwap('exit')

      if (!response.ok) {
        return {
          success: false,
          status: response.status,
          error:
            (await readJsonError(response)) ??
            `Failed to exit impersonation (HTTP ${response.status})`,
        }
      }

      const raw = await response.json()
      const data = PostApiAdminImpersonateStopResponseSchema.parse(raw)
      if (!(await adoptAccessToken(data.tokens))) {
        return { success: false, error: 'Failed to exit impersonation (no token in the answer)' }
      }

      return { success: true, data, status: response.status }
    } catch (err) {
      return {
        success: false,
        error: err instanceof Error ? err.message : 'Network error while stopping impersonation',
      }
    }
  },
}
