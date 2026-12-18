// Admin API service
import { httpClient } from './httpClient'
import { confirmManagedHeaders } from './managedAccount'
import {
  DeleteAdminRemoveAdminGrantResponseSchema,
  GetAdminGetUsersResponseSchema,
  GetAdminVoiceLiveSessionsResponseSchema,
  LevelGrantView,
  PatchAdminUpdateUserLevelResponseSchema,
  PostAdminCreateUserAccountResponseSchema,
  PostAdminVoiceLiveKillResponseSchema,
  PutAdminVoiceLiveWebrtcResponseSchema,
  PostAdminResendUserVerificationResponseSchema,
  PostAdminVerifyUserResponseSchema,
  SearchAdminUsersResponseSchema,
} from '@/generated/api-schemas'
import { z } from 'zod'
import type { AdminUserSort } from '@/utils/adminUserSorts'
import type { AccountOrigin } from '@/utils/accountOrigins'

// Create a more flexible schema that accepts datetime strings with or without offset
const originalUserSchema = GetAdminGetUsersResponseSchema.shape.users.element
// Use omit to remove the strict datetime field, email field, and level field, then extend with more flexible fields
const FlexibleAdminUserSchema = originalUserSchema
  .omit({
    created: true,
    email: true,
    level: true,
    lastActive: true,
    lastActiveVia: true,
    origin: true,
    originRef: true,
  })
  .extend({
    created: z.string(), // Accept any string for created date (more flexible than datetime format)
    // Email field can be: valid email, phone number (flexible format), or null
    // Backend provides phone from BUSERDETAILS['phone'] if email is missing
    // Permissive: accept any non-empty string (admin display, not input validation)
    // Strict .email() rejects valid edge cases like TLDs with digits
    email: z.string().nullable().optional(),
    // Any level code is kept as it is, so the list shows a level this build
    // does not know by its own name and never as another one.
    level: z.string(),
    // Absent from a server that does not record activity yet; null means never.
    lastActive: z.number().int().nullable().optional(),
    // A channel this build does not know is kept and shown without a name.
    lastActiveVia: z.string().nullable().optional(),
    // Its sign-in manages the account; absent from an older server.
    managed: z.boolean().optional(),
    // An origin this build does not know reads as unknown; absent from an
    // older server.
    origin: z.string().optional(),
    originRef: z.string().nullable().optional(),
  })

export const AdminUserSchema = FlexibleAdminUserSchema
export type AdminUser = z.infer<typeof AdminUserSchema>

// Create a flexible response schema that uses the flexible user schema
const FlexibleGetAdminUsersResponseSchema = GetAdminGetUsersResponseSchema.extend({
  users: z.array(FlexibleAdminUserSchema),
})

export type GetAdminUsersResponse = z.infer<typeof FlexibleGetAdminUsersResponseSchema>
export type LevelGrant = z.infer<typeof LevelGrantView>
export type LevelChange =
  | z.infer<typeof PatchAdminUpdateUserLevelResponseSchema>
  | z.infer<typeof DeleteAdminRemoveAdminGrantResponseSchema>
export type AdminUserSearchHit = NonNullable<
  z.infer<typeof SearchAdminUsersResponseSchema>['users']
>[number]

export interface SystemPrompt {
  id: number
  topic: string
  language: string
  shortDescription: string
  prompt: string
  selectionRules: string | null
}

export interface UsageStats {
  period: string
  total_requests: number
  total_tokens: number
  total_cost: number
  avg_latency: number
  byAction: Record<string, { count: number; tokens: number; cost: number }>
  byProvider: Record<string, { count: number; tokens: number; cost: number }>
  byModel: Record<string, { count: number; tokens: number; cost: number }>
  topUsers: Array<{
    id: number
    email: string
    level: string
    requests: number
    tokens: number
    cost: number
  }>
}

export interface SystemOverview {
  totalUsers: number
  usersByLevel: Record<string, number>
  recentUsers: Array<{
    id: number
    email: string
    level: string
    created: string
    emailVerified: boolean
  }>
}

export interface RegistrationAnalytics {
  timeline: Array<{
    date: string
    count: number
    byProvider: Record<string, number>
    byType: Record<string, number>
  }>
  byProvider: Record<string, number>
  byType: Record<string, number>
  period: string
  groupBy: string
}

export const adminApi = {
  async searchUsers(query: string): Promise<AdminUserSearchHit[]> {
    const data = await httpClient('/api/v1/admin/users/search', {
      method: 'GET',
      params: { q: query },
      schema: SearchAdminUsersResponseSchema,
    })
    return data.users ?? []
  },

  async getUsers(
    page = 1,
    limit = 50,
    search = '',
    sort: AdminUserSort = 'newest',
    origin: AccountOrigin | '' = ''
  ): Promise<GetAdminUsersResponse> {
    const params = new URLSearchParams({
      page: page.toString(),
      limit: limit.toString(),
    })
    if (search) {
      params.append('search', search)
    }
    if (sort !== 'newest') {
      params.append('sort', sort)
    }
    if (origin) {
      params.append('origin', origin)
    }
    const response = await httpClient(`/api/v1/admin/users?${params}`, {
      schema: FlexibleGetAdminUsersResponseSchema,
    })
    return response
  },

  // `confirmManaged` is the id of an account its sign-in manages, once the
  // administrator confirmed the change (`useManagedAccountConfirm`).
  async updateUserLevel(userId: number, level: string, confirmManaged?: number) {
    return httpClient(`/api/v1/admin/users/${userId}/level`, {
      method: 'PATCH',
      body: JSON.stringify({ level }),
      headers: confirmManagedHeaders(confirmManaged),
      schema: PatchAdminUpdateUserLevelResponseSchema,
    })
  },

  async removeAdminGrant(userId: number, confirmManaged?: number) {
    return httpClient(`/api/v1/admin/users/${userId}/grants/admin`, {
      method: 'DELETE',
      headers: confirmManagedHeaders(confirmManaged),
      schema: DeleteAdminRemoveAdminGrantResponseSchema,
    })
  },

  async createUserAccount(input: {
    email: string
    displayName: string
    level: string
    password: string
  }) {
    return httpClient('/api/v1/admin/users/accounts', {
      method: 'POST',
      body: JSON.stringify({
        email: input.email,
        display_name: input.displayName,
        level: input.level,
        password: input.password,
      }),
      schema: PostAdminCreateUserAccountResponseSchema,
    })
  },

  async markUserVerified(userId: number, confirmManaged?: number) {
    return httpClient(`/api/v1/admin/users/${userId}/verify`, {
      method: 'POST',
      headers: confirmManagedHeaders(confirmManaged),
      schema: PostAdminVerifyUserResponseSchema,
    })
  },

  async resendUserVerification(userId: number, confirmManaged?: number) {
    return httpClient(`/api/v1/admin/users/${userId}/resend-verification`, {
      method: 'POST',
      headers: confirmManagedHeaders(confirmManaged),
      schema: PostAdminResendUserVerificationResponseSchema,
    })
  },

  async deleteUser(
    userId: number,
    confirmManaged?: number
  ): Promise<{ success: boolean; message: string }> {
    return httpClient<{ success: boolean; message: string }>(`/api/v1/admin/users/${userId}`, {
      method: 'DELETE',
      headers: confirmManagedHeaders(confirmManaged),
    })
  },

  async getSystemPrompts(): Promise<{ prompts: SystemPrompt[] }> {
    return httpClient<{ prompts: SystemPrompt[] }>('/api/v1/admin/prompts')
  },

  async updatePrompt(
    promptId: number,
    data: Partial<SystemPrompt>
  ): Promise<{ success: boolean; prompt: SystemPrompt }> {
    return httpClient<{ success: boolean; prompt: SystemPrompt }>(
      `/api/v1/admin/prompts/${promptId}`,
      {
        method: 'PATCH',
        body: JSON.stringify(data),
      }
    )
  },

  async getUsageStats(period: 'day' | 'week' | 'month' | 'all' = 'week'): Promise<UsageStats> {
    return httpClient<UsageStats>(`/api/v1/admin/usage-stats?period=${period}`)
  },

  async listLiveSessions() {
    return httpClient('/api/v1/admin/voice/live/sessions', {
      schema: GetAdminVoiceLiveSessionsResponseSchema,
    })
  },

  async setLiveVoiceWebRtc(enabled: boolean) {
    return httpClient('/api/v1/admin/voice/live/webrtc', {
      method: 'PUT',
      body: JSON.stringify({ enabled }),
      schema: PutAdminVoiceLiveWebrtcResponseSchema,
    })
  },

  async killLiveSession(sessionId: number) {
    return httpClient(`/api/v1/admin/voice/live/sessions/${sessionId}/kill`, {
      method: 'POST',
      schema: PostAdminVoiceLiveKillResponseSchema,
    })
  },

  async getOverview(): Promise<SystemOverview> {
    return httpClient<SystemOverview>('/api/v1/admin/overview')
  },

  async getRegistrationAnalytics(
    period: '7d' | '30d' | '90d' | '1y' | 'all' = '30d',
    groupBy: 'day' | 'week' | 'month' = 'day'
  ): Promise<RegistrationAnalytics> {
    return httpClient<RegistrationAnalytics>(
      `/api/v1/admin/analytics/registrations?period=${period}&groupBy=${groupBy}`
    )
  },
}
