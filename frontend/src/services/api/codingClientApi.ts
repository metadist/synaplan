/**
 * Connecting Kilo Code and OpenCode: the setup the app page shows, and the
 * decision of the signed-in person about a terminal that asks to sign in.
 */
import type { z } from 'zod'
import {
  CodingClientLoginDecideResponseSchema,
  CodingClientLoginShowResponseSchema,
  CodingClientSetupResponseSchema,
} from '@/generated/api-schemas'
import { httpClient } from './httpClient'

export type CodingClientSetup = z.infer<typeof CodingClientSetupResponseSchema>
export type CodingModel = CodingClientSetup['models'][number]
export type CodingLogin = z.infer<typeof CodingClientLoginShowResponseSchema>
export type CodingLoginStatus = CodingLogin['status']

const LOGIN = '/api/v1/coding-client/login'

export const codingClientApi = {
  setup(): Promise<CodingClientSetup> {
    return httpClient('/api/v1/coding-client', { schema: CodingClientSetupResponseSchema })
  },

  login(code: string): Promise<CodingLogin> {
    return httpClient(`${LOGIN}?code=${encodeURIComponent(code)}`, {
      schema: CodingClientLoginShowResponseSchema,
    })
  },

  async decideLogin(code: string, approve: boolean): Promise<CodingLoginStatus> {
    const { status } = await httpClient(LOGIN, {
      method: 'POST',
      body: JSON.stringify({ code, approve }),
      schema: CodingClientLoginDecideResponseSchema,
    })
    return status
  },
}
