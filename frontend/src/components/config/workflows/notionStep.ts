import { ApiError } from '@/services/api/httpClient'
import { notionAppApi, type NotionAppStatus } from '@/services/api/notionAppApi'

/**
 * Whether switches and connection let a "Save to Notion" step run. `off`: the Notion
 * app is turned off, its endpoints answer 404. `unknown`: not asked yet or no
 * answer, so the step is not offered and no reason is claimed.
 */
export type NotionStepState = NotionAppStatus['save_step'] | 'off' | 'unknown'

export async function loadNotionStepState(): Promise<NotionStepState> {
  try {
    return (await notionAppApi.status()).save_step
  } catch (err) {
    return err instanceof ApiError && err.status === 404 ? 'off' : 'unknown'
  }
}
