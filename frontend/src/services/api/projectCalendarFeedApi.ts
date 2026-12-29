import { z } from 'zod'
import { httpClient } from './httpClient'
import { browserTimezone } from '@/utils/zonedDay'
import { ProjectCalendarFeed, ProjectCalendarFeedAnswer } from '@/generated/api-schemas'

export type CalendarFeed = z.infer<typeof ProjectCalendarFeed>

async function ask(
  projectId: string,
  method: 'GET' | 'POST' | 'DELETE',
  rest = ''
): Promise<CalendarFeed | null> {
  const data = await httpClient(
    `/api/v1/projects/${encodeURIComponent(projectId)}/calendar-feed${rest}`,
    {
      method,
      // A calendar app names no zone, so the server keeps the one of this screen.
      body: method === 'POST' ? JSON.stringify({ timezone: browserTimezone() }) : undefined,
      schema: ProjectCalendarFeedAnswer,
    }
  )
  return data.feed
}

/** The person's own calendar subscription address of a project; null while there is none. */
export const projectCalendarFeedApi = {
  get: (projectId: string) => ask(projectId, 'GET'),
  create: (projectId: string) => ask(projectId, 'POST'),
  /** The address before stops working at once. */
  renew: (projectId: string) => ask(projectId, 'POST', '/renew'),
  remove: (projectId: string) => ask(projectId, 'DELETE'),
}
