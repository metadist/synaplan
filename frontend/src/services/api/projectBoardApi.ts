import { z } from 'zod'
import { httpClient } from './httpClient'
import {
  GetApiProjectsBoardChangesResponseSchema,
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

/** What a person answers to something the AI proposed. */
export type BoardDecision = { state: 'open' | 'dropped' } | { proposedChange: 'accept' | 'reject' }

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

  async decide(projectId: string, itemId: string, decision: BoardDecision): Promise<BoardItem> {
    const data = await httpClient(path(projectId, `/items/${encodeURIComponent(itemId)}`), {
      method: 'PATCH',
      body: JSON.stringify(decision),
      schema: PatchApiProjectsItemsUpdateResponseSchema,
    })
    return data.item
  },
}
