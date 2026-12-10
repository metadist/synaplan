/**
 * Model ids for the API page — `GET /api/v1/apikeys/models`.
 *
 * The ids a key gets from `GET /v1/models`, with the facts a client asks for
 * when a model is added by hand, and the published assistants as
 * `assistant:<slug>`. Session only.
 */
import type { z } from 'zod'
import { GetApiKeysModelsResponseSchema } from '@/generated/api-schemas'
import { httpClient } from './httpClient'

export type ApiModelIdsResponse = z.infer<typeof GetApiKeysModelsResponseSchema>
export type ApiModelId = ApiModelIdsResponse['models'][number]
export type ApiAssistantId = ApiModelIdsResponse['assistants'][number]

export async function fetchApiModelIds(): Promise<ApiModelIdsResponse> {
  return httpClient('/api/v1/apikeys/models', {
    schema: GetApiKeysModelsResponseSchema,
  })
}
