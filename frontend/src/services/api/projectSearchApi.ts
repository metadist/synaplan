import { z } from 'zod'
import { httpClient } from './httpClient'
import { GetApiProjectsSearchResponseSchema } from '@/generated/api-schemas'

export type ProjectSearchAnswer = z.infer<typeof GetApiProjectsSearchResponseSchema>
export type SearchChatHit = ProjectSearchAnswer['chats'][number]
export type SearchMessageHit = ProjectSearchAnswer['messages'][number]
export type SearchItemHit = ProjectSearchAnswer['items'][number]
export type SearchFileHit = ProjectSearchAnswer['files'][number]
/** A piece of a found text; `match` marks a word that was searched for. */
export type SearchPart = SearchFileHit['name'][number]

export const projectSearchApi = {
  /** `offset` is the `next` of the page before. */
  async search(projectId: string, query: string, offset = 0): Promise<ProjectSearchAnswer> {
    const params = new URLSearchParams({ q: query })
    if (offset > 0) params.set('offset', String(offset))
    return httpClient(`/api/v1/projects/${encodeURIComponent(projectId)}/search?${params}`, {
      schema: GetApiProjectsSearchResponseSchema,
    })
  },
}
