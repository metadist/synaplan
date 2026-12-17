import type { z } from 'zod'
import {
  GetAdminModerationReportsResponseSchema,
  PostAdminModerationReportDecisionResponseSchema,
  PostAdminModerationReportRestoreResponseSchema,
  PostApiChatsSharedReportResponseSchema,
  PostModerationReportCreateResponseSchema,
  PatchAdminModerationUserStatusResponseSchema,
} from '@/generated/api-schemas'
import { ApiError, httpClient } from './httpClient'
import { confirmManagedHeaders } from './managedAccount'

// Types are inferred from the generated Zod schemas (per AGENTS.md: never
// hand-write interfaces for API responses).
type ModerationReportsResponse = z.infer<typeof GetAdminModerationReportsResponseSchema>
export type ModerationReport = NonNullable<ModerationReportsResponse['reports']>[number]

/** Content-moderation enums, mirrored from the backend OpenAPI contract. */
export type ReportContentType = 'message' | 'file' | 'chat'
export type ReportKind = 'ai_output' | 'shared_content'
export type ReportReason =
  | 'spam'
  | 'harassment'
  | 'hate_speech'
  | 'violence'
  | 'sexual_content'
  | 'csae'
  | 'illegal'
  | 'other'
  | 'inaccurate'
  | 'harmful_advice'
export type ReportStatus = 'open' | 'reviewed' | 'actioned' | 'dismissed'
export type ReportDecision = 'remove' | 'dismiss' | 'review'
export type AccountStatus = 'active' | 'suspended' | 'banned'

/** The error code the server answers when content was removed from sharing. */
export const CONTENT_BLOCKED = 'content_blocked'

/**
 * The i18n key for a failed report. Server messages stay in English, so the
 * toast shows translated text for the cases a reporter can act on.
 */
export function reportErrorKey(err: unknown): string {
  if (err instanceof ApiError) {
    if (err.code === 'own_content') return 'moderation.report.ownContent'
    if (err.status === 404) return 'moderation.report.notFound'
    if (err.status === 429) return 'moderation.report.tooMany'
  }
  return 'moderation.report.error'
}

export interface PublicChatReportRequest {
  reason: ReportReason
  messageId?: number | null
  details?: string | null
  email?: string | null
}

export interface SubmitReportRequest {
  contentType: ReportContentType
  contentId: number
  reason: ReportReason
  details?: string | null
}

/**
 * Report a message or file you can see. The server decides whether it is
 * feedback on an AI answer or a report against shared content, and whose
 * content it is, so a client cannot choose who gets flagged.
 */
export async function submitContentReport(
  request: SubmitReportRequest
): Promise<z.infer<typeof PostModerationReportCreateResponseSchema>> {
  return httpClient('/api/v1/moderation/reports', {
    method: 'POST',
    body: JSON.stringify(request),
    schema: PostModerationReportCreateResponseSchema,
  })
}

/**
 * Report a chat from its public page. Works without an account; the address
 * is only used to tell the visitor the decision.
 */
export async function submitPublicChatReport(
  token: string,
  request: PublicChatReportRequest
): Promise<z.infer<typeof PostApiChatsSharedReportResponseSchema>> {
  return httpClient(`/api/v1/chats/shared/${encodeURIComponent(token)}/report`, {
    method: 'POST',
    body: JSON.stringify(request),
    schema: PostApiChatsSharedReportResponseSchema,
    skipAuth: true,
  })
}

/** Operator-only moderation API (guarded by ROLE_ADMIN on the backend). */
export const adminModerationApi = {
  listReports: async (
    status: ReportStatus | '' = '',
    page = 1,
    perPage = 25
  ): Promise<ModerationReportsResponse> => {
    const params = new URLSearchParams({ page: page.toString(), perPage: perPage.toString() })
    if (status) {
      params.append('status', status)
    }
    return httpClient(`/api/v1/admin/moderation/reports?${params}`, {
      schema: GetAdminModerationReportsResponseSchema,
    })
  },

  decide: async (
    id: number,
    decision: ReportDecision,
    note: string | null = null
  ): Promise<z.infer<typeof PostAdminModerationReportDecisionResponseSchema>> => {
    return httpClient(`/api/v1/admin/moderation/reports/${id}/decision`, {
      method: 'POST',
      body: JSON.stringify({ decision, note }),
      schema: PostAdminModerationReportDecisionResponseSchema,
    })
  },

  restore: async (
    id: number
  ): Promise<z.infer<typeof PostAdminModerationReportRestoreResponseSchema>> => {
    return httpClient(`/api/v1/admin/moderation/reports/${id}/restore`, {
      method: 'POST',
      schema: PostAdminModerationReportRestoreResponseSchema,
    })
  },

  updateUserStatus: async (
    userId: number,
    status: AccountStatus,
    confirmManaged?: number
  ): Promise<z.infer<typeof PatchAdminModerationUserStatusResponseSchema>> => {
    return httpClient(`/api/v1/admin/moderation/users/${userId}/status`, {
      method: 'PATCH',
      body: JSON.stringify({ status }),
      headers: confirmManagedHeaders(confirmManaged),
      schema: PatchAdminModerationUserStatusResponseSchema,
    })
  },
}
