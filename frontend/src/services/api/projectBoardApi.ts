import { z } from 'zod'
import { httpClient } from './httpClient'
import {
  GetApiProjectsBoardChangesResponseSchema,
  GetApiProjectsItemsListResponseSchema,
  PatchApiProjectsItemsUpdateResponseSchema,
  PostApiProjectsBoardUndoResponseSchema,
  ProjectBoardAnswerChanges,
  ProjectBoardItem,
} from '@/generated/api-schemas'

export type BoardItem = z.infer<typeof ProjectBoardItem>
export type BoardAnswerChanges = z.infer<typeof ProjectBoardAnswerChanges>
export type BoardChange = BoardAnswerChanges['changes'][number]

export interface BoardUndoResult {
  restored: number
  kept: number
  answers: BoardAnswerChanges[]
}

/** What a person does with an item: answer a proposal, finish it, open it again, remove it. */
export type BoardItemChange =
  { state: 'open' | 'done' | 'dropped' } | { proposedChange: 'accept' | 'reject' }

function path(projectId: string, rest: string): string {
  return `/api/v1/projects/${encodeURIComponent(projectId)}${rest}`
}

export const projectBoardApi = {
  /** What the AI wrote on the board after these answers. */
  async changes(projectId: string, messageIds: number[]): Promise<BoardAnswerChanges[]> {
    const data = await httpClient(path(projectId, `/changes?messageIds=${messageIds.join(',')}`), {
      schema: GetApiProjectsBoardChangesResponseSchema,
    })
    return data.answers
  },

  async undo(projectId: string, messageId: number): Promise<BoardUndoResult> {
    return httpClient(path(projectId, '/undo'), {
      method: 'POST',
      body: JSON.stringify({ messageId }),
      schema: PostApiProjectsBoardUndoResponseSchema,
    })
  },

  /** Every item of the board the person may see, without the dropped ones. */
  async items(projectId: string): Promise<BoardItem[]> {
    const data = await httpClient(path(projectId, '/items'), {
      schema: GetApiProjectsItemsListResponseSchema,
    })
    return data.items
  },

  async decide(projectId: string, itemId: string, decision: BoardItemChange): Promise<BoardItem> {
    const data = await httpClient(path(projectId, `/items/${encodeURIComponent(itemId)}`), {
      method: 'PATCH',
      body: JSON.stringify(decision),
      schema: PatchApiProjectsItemsUpdateResponseSchema,
    })
    return data.item
  },
}
