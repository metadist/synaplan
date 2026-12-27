import {
  GetApiConfigModelsDefaultsResponseSchema,
  GetApiConfigModelsListResponseSchema,
  GetApiConfigRoutingSummaryModelGetResponseSchema,
  PostApiConfigModelsDefaultsSaveResponseSchema,
} from '@/generated/api-schemas'
import type { AIModel, Capability, ProviderAvailability } from '@/types/ai-models'
import { httpClient } from './httpClient'
import { z } from 'zod'

/**
 * The models answer as the app reads it. A server older than the locked
 * models in the picker sends no `lockedChat`; it reads as an empty list.
 */
const ModelsListSchema = GetApiConfigModelsListResponseSchema.extend({
  lockedChat: GetApiConfigModelsListResponseSchema.shape.lockedChat.default([]),
})

/** A chat model the plan of the account does not include, with the lowest plan on sale that does. */
export type LockedChatModel = z.infer<typeof ModelsListSchema>['lockedChat'][number]

export interface ModelsResponse {
  success: boolean
  models: Partial<Record<Capability, AIModel[]>>
  /** Chat models a plan on sale would add, shown locked in the picker. */
  lockedChat?: LockedChatModel[]
  /** Provider-level availability of this installation (key/URL configured). */
  providers: ProviderAvailability[]
  /** Capabilities a group allow-list limits for this member. */
  restricted?: string[]
  /** Groups whose model lists were combined for this member. */
  groupLimits?: { names: string[]; combined: boolean }
}

/** The plan of an account that starts on default models of its own. */
export type DefaultsPlan = NonNullable<
  z.infer<typeof GetApiConfigModelsDefaultsResponseSchema>['plan']
>

export interface DefaultsResponse {
  success: boolean
  defaults: Record<Capability, number | null>
  locked?: Partial<Record<Capability, boolean>>
  /** `plan`: the model the plan of the account starts on, which nobody chose for it. */
  sources?: Partial<Record<Capability, 'admin' | 'group' | 'user' | 'plan'>>
  /** Set when the plan of the account has default models of its own; the reset goes back to them. */
  plan?: DefaultsPlan | null
}

export interface SaveDefaultsRequest {
  defaults: Partial<Record<Capability, number>> & { VOICE_LIVE?: number }
  /** Admin only: save the instance defaults guests and members without their own choice use. */
  global?: boolean
}

/** `user`: the signed-in person's defaults. `instance` (admin only): everyone else's. */
export type DefaultsScope = 'user' | 'instance'

export interface ModelCheckResponse {
  available: boolean
  provider_type: 'local' | 'external' | 'unknown'
  model_name: string
  service: string
  message?: string
  install_command?: string
  env_var?: string
  setup_instructions?: string
  setup_required?: boolean
}

/**
 * Get all available models grouped by capability
 */
export const getModels = async (): Promise<ModelsResponse> => {
  // The OpenAPI model object names the chat fields and passes the rest through.
  // Runtime validation keeps priceKnown; the app still uses ModelsResponse
  // because the other capability lists are not spelled out on the schema.
  const data = await httpClient('/api/v1/config/models', {
    schema: ModelsListSchema,
  })
  return data as ModelsResponse
}

/**
 * Get current default model configuration
 */
export const getDefaultModels = async (
  scope: DefaultsScope = 'user'
): Promise<DefaultsResponse> => {
  const query = scope === 'instance' ? '?scope=instance' : ''
  return httpClient<DefaultsResponse>(`/api/v1/config/models/defaults${query}`)
}

export type SaveDefaultsResponse = z.infer<typeof PostApiConfigModelsDefaultsSaveResponseSchema>

/**
 * Save default model configuration. `replaced` lists capabilities whose saved
 * model does not apply, mapped to the model that applies instead.
 */
export const saveDefaultModels = async (
  defaults: SaveDefaultsRequest
): Promise<SaveDefaultsResponse> => {
  return httpClient('/api/v1/config/models/defaults', {
    method: 'POST',
    body: JSON.stringify(defaults),
    schema: PostApiConfigModelsDefaultsSaveResponseSchema,
  })
}

/**
 * Check if a model is available/ready to use
 */
export const checkModelAvailability = async (modelId: number): Promise<ModelCheckResponse> => {
  return httpClient<ModelCheckResponse>(`/api/v1/config/models/${modelId}/check`)
}

export interface ResetDefaultsResponse {
  success: boolean
  message: string
  defaults: Record<string, number>
  /** Only when the account went back to the default models of its plan. */
  plan?: DefaultsPlan
}

export type SummaryModelResponse = z.infer<typeof GetApiConfigRoutingSummaryModelGetResponseSchema>

/**
 * Legacy admin endpoint for the leftover DEFAULTMODEL.SUMMARIZE slot.
 * Runtime no longer reads that slot — summaries use Text Analytics (ANALYZE).
 */
export const getSummaryModel = async (): Promise<SummaryModelResponse> => {
  return httpClient<SummaryModelResponse>('/api/v1/config/routing/summary-model')
}

/**
 * Save (modelId) or clear (null) the platform-wide summary model. Admin only.
 */
export const saveSummaryModel = async (
  modelId: number | null
): Promise<{ success: boolean; modelId: number | null }> => {
  return httpClient<{ success: boolean; modelId: number | null }>(
    '/api/v1/config/routing/summary-model',
    {
      method: 'POST',
      body: JSON.stringify({ modelId }),
    }
  )
}

/**
 * Take the person back to the default models they started on: those of
 * their plan when it has its own, else the suggested ones.
 */
export const resetDefaultModels = async (): Promise<ResetDefaultsResponse> => {
  return httpClient<ResetDefaultsResponse>('/api/v1/config/models/defaults/reset', {
    method: 'POST',
  })
}

export const configApi = {
  getModels,
  getDefaultModels,
  saveDefaultModels,
  checkModelAvailability,
  resetDefaultModels,
  getSummaryModel,
  saveSummaryModel,
}

// Qdrant Availability Check
const MemoryServiceCheckSchema = z.object({
  available: z.boolean(),
  configured: z.boolean(),
  error: z.string().optional(),
})

export type MemoryServiceCheck = z.infer<typeof MemoryServiceCheckSchema>

/**
 * Check Qdrant availability (lightweight, async check)
 * Uses skipAuth because this is called during app init before auth is established
 * and may run on public pages (shared chats)
 */
export async function checkMemoryServiceAvailability(): Promise<MemoryServiceCheck> {
  return httpClient('/api/v1/config/memory-service/check', {
    schema: MemoryServiceCheckSchema,
    skipAuth: true,
  })
}
