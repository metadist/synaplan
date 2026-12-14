import { z } from 'zod'
import { httpClient } from './httpClient'
import {
  GetApiApprovalsAlwaysAllowedResponseSchema,
  GetApiApprovalsListResponseSchema,
  GetApiApprovalsShowResponseSchema,
  GetApiApprovalsNotifyGetResponseSchema,
  PatchApiApprovalsNotifyPatchResponseSchema,
  PostApiApprovalsAlwaysAllowedRevokeResponseSchema,
  PostApiApprovalsApproveResponseSchema,
  PostApiApprovalsRejectResponseSchema,
} from '@/generated/api-schemas'

export type Approval = z.infer<typeof GetApiApprovalsListResponseSchema>['approvals'][number]
export type AlwaysAllowed = z.infer<
  typeof GetApiApprovalsAlwaysAllowedResponseSchema
>['entries'][number]

export const approvalsApi = {
  async list(status: 'pending' | 'decided' = 'pending'): Promise<{
    pendingCount: number
    approvals: Approval[]
  }> {
    const data = await httpClient('/api/v1/approvals', {
      params: { status },
      schema: GetApiApprovalsListResponseSchema,
    })
    return { pendingCount: data.pendingCount, approvals: data.approvals }
  },

  async get(id: number): Promise<Approval> {
    const data = await httpClient(`/api/v1/approvals/${id}`, {
      schema: GetApiApprovalsShowResponseSchema,
    })
    return data.approval
  },

  async approve(id: number, alwaysAllow = false, assistantKey?: string): Promise<Approval> {
    const data = await httpClient(`/api/v1/approvals/${id}/approve`, {
      method: 'POST',
      body: JSON.stringify({ alwaysAllow, assistantKey: assistantKey ?? null }),
      schema: PostApiApprovalsApproveResponseSchema,
    })
    return data.approval
  },

  async reject(id: number, reason?: string): Promise<Approval> {
    const data = await httpClient(`/api/v1/approvals/${id}/reject`, {
      method: 'POST',
      body: JSON.stringify({ reason: reason ?? null }),
      schema: PostApiApprovalsRejectResponseSchema,
    })
    return data.approval
  },

  async alwaysAllowed(): Promise<AlwaysAllowed[]> {
    const data = await httpClient('/api/v1/approvals/always-allowed', {
      schema: GetApiApprovalsAlwaysAllowedResponseSchema,
    })
    return data.entries
  },

  async revokeAlwaysAllowed(entry: AlwaysAllowed): Promise<AlwaysAllowed[]> {
    const data = await httpClient('/api/v1/approvals/always-allowed/revoke', {
      method: 'POST',
      body: JSON.stringify({ scope: entry.scope, tool: entry.tool }),
      schema: PostApiApprovalsAlwaysAllowedRevokeResponseSchema,
    })
    return data.entries
  },

  async getNotifyMode(): Promise<{ mode: 'instant' | 'digest'; mailConfigured: boolean }> {
    const data = await httpClient('/api/v1/approvals/notify-setting', {
      schema: GetApiApprovalsNotifyGetResponseSchema,
    })
    return { mode: data.mode, mailConfigured: data.mailConfigured !== false }
  },

  async setNotifyMode(mode: 'instant' | 'digest'): Promise<'instant' | 'digest'> {
    const data = await httpClient('/api/v1/approvals/notify-setting', {
      method: 'PATCH',
      body: JSON.stringify({ mode }),
      schema: PatchApiApprovalsNotifyPatchResponseSchema,
    })
    return data.mode
  },
}
