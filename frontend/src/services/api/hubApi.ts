import type { z } from 'zod'
import { httpClient } from './httpClient'
import {
  GetApiHubSharingResponseSchema,
  GetApiHubToolsResponseSchema,
  PutApiHubShareResponseSchema,
} from '@/generated/api-schemas'

/**
 * Apps → Hub: what the person shares through the hub, and what a client
 * sees. Choosing what is shared works in the browser session only; the
 * server refuses every API key there.
 */

export type HubService = z.infer<typeof GetApiHubSharingResponseSchema>['services'][number]
export type HubLevel = HubService['level']
export type HubServiceKind = HubService['kind']
export type HubTool = z.infer<typeof GetApiHubToolsResponseSchema>['tools'][number]

export const hubApi = {
  async sharing(): Promise<HubService[]> {
    const data = await httpClient('/api/v1/hub/sharing', {
      method: 'GET',
      schema: GetApiHubSharingResponseSchema,
    })
    return data.services
  },

  async share(kind: HubServiceKind, id: number, level: HubLevel): Promise<HubService> {
    const data = await httpClient(`/api/v1/hub/sharing/${kind}/${id}`, {
      method: 'PUT',
      body: JSON.stringify({ level }),
      schema: PutApiHubShareResponseSchema,
    })
    return data.service
  },

  /** In the browser session: every tool a client with `hub:write` reaches. */
  async tools(): Promise<HubTool[]> {
    const data = await httpClient('/api/v1/hub/tools', {
      method: 'GET',
      schema: GetApiHubToolsResponseSchema,
    })
    return data.tools
  },
}
