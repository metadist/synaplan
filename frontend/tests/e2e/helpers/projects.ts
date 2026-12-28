import { expect, type APIRequestContext } from '@playwright/test'
import { getApiUrl } from '../config/config'
import { getAuthHeaders } from './auth'

/** A project made over the API. It goes with its chats when `run` ends. */
export async function withNewProject(
  request: APIRequestContext,
  credentials: Parameters<typeof getAuthHeaders>[1],
  name: string,
  run: (projectId: string) => Promise<void>
): Promise<void> {
  const headers = await getAuthHeaders(request, credentials)
  const projects = `${getApiUrl()}/api/v1/projects`
  const created = await request.post(projects, { headers, data: { name } })
  expect(created.ok()).toBeTruthy()
  const projectId = ((await created.json()) as { project: { id: string } }).project.id
  try {
    await run(projectId)
  } finally {
    await request.delete(`${projects}/${projectId}?chats=delete`, { headers })
  }
}
