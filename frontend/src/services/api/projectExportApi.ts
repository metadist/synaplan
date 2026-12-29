import { z } from 'zod'
import { getApiBaseUrl, httpClient } from './httpClient'
import { GetApiProjectsExportPlanResponseSchema } from '@/generated/api-schemas'

export type ProjectExportPlan = z.infer<typeof GetApiProjectsExportPlanResponseSchema>
export type ProjectExportGroup = ProjectExportPlan['groups'][number]

function path(projectId: string): string {
  return `/api/v1/projects/${encodeURIComponent(projectId)}/export`
}

export const projectExportApi = {
  /** How large the export is, whole and by group, and what will not be in it. */
  plan(projectId: string, signal?: AbortSignal): Promise<ProjectExportPlan> {
    return httpClient(`${path(projectId)}/plan`, {
      schema: GetApiProjectsExportPlanResponseSchema,
      signal,
    })
  },

  /**
   * The address of the ZIP.
   *
   * @param group only the files of this group, '' for those without one; null for all
   */
  url(projectId: string, group: string | null, timezone: string): string {
    const query = new URLSearchParams({ timezone })
    if (group !== null) query.set('group', group)
    return `${getApiBaseUrl()}${path(projectId)}?${query}`
  },
}
