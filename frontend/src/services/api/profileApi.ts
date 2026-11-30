/**
 * Profile API - User Profile Management
 */

import { SetInitialPasswordResponseSchema } from '@/generated/api-schemas'
import { httpClient } from './httpClient'

export interface Profile {
  email: string
  pendingEmail?: string | null
  firstName: string
  lastName: string
  phone: string
  companyName: string
  vatId: string
  street: string
  zipCode: string
  city: string
  country: string
  language: string
  timezone: string
  invoiceEmail: string
  memoriesEnabled: boolean
  emailKeyword?: string | null
  personalEmailAddress: string
  canChangePassword?: boolean
  authProvider?: string
  isExternalAuth?: boolean
  externalAuthInfo?: {
    lastLogin?: string
  } | null
  isAdmin?: boolean
}

export interface ProfileResponse {
  success: boolean
  profile: Profile
}

export interface EmailKeywordResponse {
  success: boolean
  keyword: string | null
  emailAddress: string
  /** smart@ on the domain the server is configured for (SMART_MAILBOX_DOMAINS) */
  baseAddress: string
}

export const profileApi = {
  async getProfile(): Promise<ProfileResponse> {
    return httpClient<ProfileResponse>('/api/v1/profile', {
      method: 'GET',
    })
  },

  async updateProfile(
    profileData: Partial<Profile>,
    currentPassword?: string
  ): Promise<{
    success?: boolean
    message?: string
    email?: string
    pendingEmail?: string | null
  }> {
    const payload: Record<string, unknown> = { ...profileData }
    if (currentPassword) {
      payload.currentPassword = currentPassword
    }
    return httpClient('/api/v1/profile', {
      method: 'PUT',
      body: JSON.stringify(payload),
    })
  },

  async setInitialPassword(newPassword: string): Promise<{ success: boolean }> {
    return httpClient('/api/v1/profile/password/initial', {
      method: 'POST',
      body: JSON.stringify({ newPassword }),
      schema: SetInitialPasswordResponseSchema,
    })
  },

  async changePassword(currentPassword: string, newPassword: string): Promise<unknown> {
    return httpClient('/api/v1/profile/password', {
      method: 'PUT',
      body: JSON.stringify({ currentPassword, newPassword }),
    })
  },

  async getEmailKeyword(): Promise<EmailKeywordResponse> {
    return httpClient<EmailKeywordResponse>('/api/v1/profile/email-keyword', {
      method: 'GET',
    })
  },

  async setEmailKeyword(keyword: string): Promise<EmailKeywordResponse> {
    return httpClient<EmailKeywordResponse>('/api/v1/profile/email-keyword', {
      method: 'PUT',
      body: JSON.stringify({ keyword }),
    })
  },

  async deleteAccount(password: string): Promise<unknown> {
    return httpClient('/api/v1/profile', {
      method: 'DELETE',
      body: JSON.stringify({ password }),
    })
  },
}
