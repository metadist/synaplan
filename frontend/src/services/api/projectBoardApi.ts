import { z } from 'zod'
import { httpClient } from './httpClient'
import {
  GetApiProjectsBoardBoardResponseSchema,
  GetApiProjectsBoardChangesResponseSchema,
  GetApiProjectsItemsListResponseSchema,
  PatchApiProjectsItemsUpdateResponseSchema,
  PostApiProjectsBoardFilesResponseSchema,
  PostApiProjectsBoardOpenedResponseSchema,
  PostApiProjectsBoardRefreshResponseSchema,
  PostApiProjectsBoardUndoResponseSchema,
  PostApiProjectsItemsAnswerResponseSchema,
  PostApiProjectsItemsCreateResponseSchema,
  PostApiProjectsItemsQuickResponseSchema,
  ProjectBoardAnswerChanges,
  ProjectBoardItem,
} from '@/generated/api-schemas'

export type BoardItem = z.infer<typeof ProjectBoardItem>
export type BoardAnswerChanges = z.infer<typeof ProjectBoardAnswerChanges>
export type BoardChange = BoardAnswerChanges['changes'][number]
export type BoardStatus = z.infer<typeof GetApiProjectsBoardBoardResponseSchema>

/** The project's files the board has not read to their end, and what they wait for. */
export type BoardFiles = z.infer<typeof PostApiProjectsBoardFilesResponseSchema>

export interface BoardUndoResult {
  restored: number
  kept: number
  answers: BoardAnswerChanges[]
}

/** The most characters the server takes for a note and for its details. */
export const NOTE_TITLE_MAX = 200
export const NOTE_DETAIL_MAX = 1000

export interface NoteFields {
  title: string
  detail: string | null
}

/** What a person does with an item: answer a proposal, finish it, open it again, remove it, correct it. */
export type BoardItemChange =
  { state: 'open' | 'done' | 'dropped' } | { proposedChange: 'accept' | 'reject' } | NoteFields

/** One answer to several proposals; `undo` makes what was answered wait again. */
export type BoardAnswer = 'accept' | 'reject' | 'undo'

export interface BoardAnswerResult {
  /** The items the answer changed, as they are now */
  items: BoardItem[]
  /** How many were left alone: answered elsewhere, or changed since */
  kept: number
}

/** What a typed line became: its items, and whether it had to be taken as typed. */
export interface QuickAddResult {
  items: BoardItem[]
  asTyped: boolean
}

function path(projectId: string, rest: string): string {
  return `/api/v1/projects/${encodeURIComponent(projectId)}${rest}`
}

export const projectBoardApi = {
  /** The top of the Overview: the written status and how far the tasks are. */
  async board(projectId: string): Promise<BoardStatus> {
    return httpClient(path(projectId, '/board'), {
      schema: GetApiProjectsBoardBoardResponseSchema,
    })
  },

  /** Count that the board came on screen: the project and the day, not who it was. */
  async opened(projectId: string): Promise<void> {
    await httpClient(path(projectId, '/board/opened'), {
      method: 'POST',
      schema: PostApiProjectsBoardOpenedResponseSchema,
    })
  },

  /**
   * Ask for the status to be written anew, for a project whose status is of
   * an earlier day. Says whether one is under way: the server asks for none
   * while there is nothing new to say. It is written in the given language.
   */
  async refresh(projectId: string, language: string): Promise<boolean> {
    const data = await httpClient(path(projectId, '/board/refresh'), {
      method: 'POST',
      body: JSON.stringify({ language }),
      schema: PostApiProjectsBoardRefreshResponseSchema,
    })
    return data.queued
  },

  /**
   * Have the board read the files it has not read yet. It can be asked
   * again at any time: a file that is queued is not queued twice.
   */
  async readFiles(projectId: string): Promise<BoardFiles> {
    return httpClient(path(projectId, '/board/files'), {
      method: 'POST',
      schema: PostApiProjectsBoardFilesResponseSchema,
    })
  },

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

  /** Add what was typed in one line; the server reads the day, the time and the person in it. */
  async quick(
    projectId: string,
    kind: 'task' | 'date',
    text: string,
    timezone: string
  ): Promise<QuickAddResult> {
    return httpClient(path(projectId, '/items/quick'), {
      method: 'POST',
      body: JSON.stringify({ kind, text, timezone }),
      schema: PostApiProjectsItemsQuickResponseSchema,
    })
  },

  /** Add a note as it was typed; no model reads it. */
  async addNote(projectId: string, title: string): Promise<BoardItem> {
    const data = await httpClient(path(projectId, '/items'), {
      method: 'POST',
      body: JSON.stringify({ kind: 'note', title }),
      schema: PostApiProjectsItemsCreateResponseSchema,
    })
    return data.item
  },

  async decide(projectId: string, itemId: string, decision: BoardItemChange): Promise<BoardItem> {
    const data = await httpClient(path(projectId, `/items/${encodeURIComponent(itemId)}`), {
      method: 'PATCH',
      body: JSON.stringify(decision),
      schema: PatchApiProjectsItemsUpdateResponseSchema,
    })
    return data.item
  },

  async answer(
    projectId: string,
    itemIds: string[],
    answer: BoardAnswer
  ): Promise<BoardAnswerResult> {
    return httpClient(path(projectId, '/items/answer'), {
      method: 'POST',
      body: JSON.stringify({ items: itemIds, answer }),
      schema: PostApiProjectsItemsAnswerResponseSchema,
    })
  },
}
