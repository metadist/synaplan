import { z } from 'zod'
import { httpClient } from './httpClient'
import {
  DeleteApiProjectsChatsLeaveResponseSchema,
  DeleteApiProjectsDeleteResponseSchema,
  DeleteApiProjectsSharingLeaveResponseSchema,
  DeleteApiProjectsSourcesRemoveResponseSchema,
  GetApiProjectsChatsListResponseSchema,
  GetApiProjectsGetResponseSchema,
  GetApiProjectsListResponseSchema,
  GetApiProjectsSharingMembersResponseSchema,
  GetApiProjectsSourcesListResponseSchema,
  PatchApiProjectsSharingChatResponseSchema,
  PatchApiProjectsSourcesMoveResponseSchema,
  PatchApiProjectsUpdateResponseSchema,
  PostApiProjectsChatsCreateResponseSchema,
  PostApiProjectsCreateResponseSchema,
  PostApiProjectsGroupsRenameResponseSchema,
  PostApiProjectsSharingChatsResponseSchema,
  PostApiProjectsSharingSourceResponseSchema,
  PostApiProjectsSourcesAddResponseSchema,
  PostApiProjectsSourcesReadResponseSchema,
  PostApiProjectsSourcesRefreshResponseSchema,
  Project,
  ProjectChat,
  ProjectMember,
  ProjectSource,
  PutApiProjectsChatsJoinResponseSchema,
} from '@/generated/api-schemas'

export type ProjectItem = z.infer<typeof Project>
export type ProjectChatItem = z.infer<typeof ProjectChat>
export type ProjectMemberItem = z.infer<typeof ProjectMember>
export type ProjectSourceItem = z.infer<typeof ProjectSource>
export type ProjectSourceState = ProjectSourceItem['state']
export type ProjectSourceKind = ProjectSourceItem['kind']

export type ProjectSourceInput =
  { type: 'link'; url: string } | { type: 'text'; title: string; text: string }

export interface ProjectPatch {
  name?: string
  description?: string | null
  instructions?: string | null
  pinned?: boolean
  /** The ISO 4217 code of the costs. `null` takes a picked currency back. */
  currency?: string | null
}

export interface AddSourcesResult {
  sources: ProjectSourceItem[]
  /**
   * `code` says why in a word the app translates; `error` is the server's
   * English text. `resetAt` is the Unix time at which a used-up limit frees
   * again.
   */
  errors: { filename: string; error: string; code?: string; resetAt?: number }[]
}

/** One part of a project's files: a long list is handed out in several. */
export interface ProjectSourcesPart {
  sources: ProjectSourceItem[]
  /** What the part after this one is asked for with; null when this is the last. */
  next: string | null
}

export type DeleteChatsMode = 'keep' | 'delete'

const BASE = '/api/v1/projects'

function path(projectId: string, rest = ''): string {
  return `${BASE}/${encodeURIComponent(projectId)}${rest}`
}

function addedOf(data: z.infer<typeof PostApiProjectsSourcesAddResponseSchema>): AddSourcesResult {
  return {
    sources: data.sources,
    errors: data.errors.map((e) => ({
      filename: e.filename ?? '',
      error: e.error ?? '',
      code: e.code,
      resetAt: e.resetAt,
    })),
  }
}

export const projectsApi = {
  /**
   * The projects the account works in, its own and those of others, whether
   * it can make one, and whether the project board, its calendar files and
   * the export are on for its own.
   */
  async list(): Promise<{
    projects: ProjectItem[]
    canCreate: boolean
    board: boolean
    calendarFiles: boolean
    export: boolean
  }> {
    const data = await httpClient(BASE, { schema: GetApiProjectsListResponseSchema })
    // A server from before calendar files or the export does not say; there they are off.
    return {
      projects: data.projects,
      // A server from before sharing lists projects only for who can make one.
      canCreate: data.canCreate ?? true,
      board: data.board,
      calendarFiles: data.calendarFiles ?? false,
      export: data.export ?? false,
    }
  },

  async create(name: string, description?: string): Promise<ProjectItem> {
    const data = await httpClient(BASE, {
      method: 'POST',
      body: JSON.stringify(description ? { name, description } : { name }),
      schema: PostApiProjectsCreateResponseSchema,
    })
    return data.project
  },

  async get(projectId: string): Promise<ProjectItem> {
    const data = await httpClient(path(projectId), { schema: GetApiProjectsGetResponseSchema })
    return data.project
  },

  async update(projectId: string, patch: ProjectPatch): Promise<ProjectItem> {
    const data = await httpClient(path(projectId), {
      method: 'PATCH',
      body: JSON.stringify(patch),
      schema: PatchApiProjectsUpdateResponseSchema,
    })
    return data.project
  },

  async remove(projectId: string, chats: DeleteChatsMode): Promise<void> {
    await httpClient(`${path(projectId)}?chats=${chats}`, {
      method: 'DELETE',
      schema: DeleteApiProjectsDeleteResponseSchema,
    })
  },

  /** One part of the project's files, the newest first; `after` is the `next` of the part before. */
  async listSources(projectId: string, after: string | null = null): Promise<ProjectSourcesPart> {
    const data = await httpClient(path(projectId, '/sources'), {
      params: after === null ? undefined : { after },
      schema: GetApiProjectsSourcesListResponseSchema,
    })
    return { sources: data.sources, next: data.next ?? null }
  },

  async addFiles(projectId: string, files: File[]): Promise<AddSourcesResult> {
    const form = new FormData()
    for (const file of files) {
      form.append('files[]', file)
    }
    const data = await httpClient(path(projectId, '/sources'), {
      method: 'POST',
      body: form,
      schema: PostApiProjectsSourcesAddResponseSchema,
    })
    return addedOf(data)
  },

  async addSource(projectId: string, input: ProjectSourceInput): Promise<AddSourcesResult> {
    const data = await httpClient(path(projectId, '/sources'), {
      method: 'POST',
      body: JSON.stringify(input),
      schema: PostApiProjectsSourcesAddResponseSchema,
    })
    return addedOf(data)
  },

  async refreshSource(projectId: string, fileId: number): Promise<ProjectSourceItem> {
    const data = await httpClient(path(projectId, `/sources/${fileId}/refresh`), {
      method: 'POST',
      schema: PostApiProjectsSourcesRefreshResponseSchema,
    })
    return data.source
  },

  /** Reads every file that waits unread, in the background. Answers how many were queued. */
  async readSources(projectId: string): Promise<number> {
    const data = await httpClient(path(projectId, '/sources/read'), {
      method: 'POST',
      schema: PostApiProjectsSourcesReadResponseSchema,
    })
    return data.queued
  },

  /** Moves a file into a group; `null` takes it out of every group. */
  async moveSource(
    projectId: string,
    fileId: number,
    group: string | null
  ): Promise<ProjectSourceItem> {
    const data = await httpClient(path(projectId, `/sources/${fileId}`), {
      method: 'PATCH',
      body: JSON.stringify({ group }),
      schema: PatchApiProjectsSourcesMoveResponseSchema,
    })
    return data.source
  },

  async renameGroup(projectId: string, from: string, to: string): Promise<number> {
    const data = await httpClient(path(projectId, '/groups/rename'), {
      method: 'POST',
      body: JSON.stringify({ from, to }),
      schema: PostApiProjectsGroupsRenameResponseSchema,
    })
    return data.moved
  },

  async removeSource(projectId: string, fileId: number): Promise<void> {
    await httpClient(path(projectId, `/sources/${fileId}`), {
      method: 'DELETE',
      schema: DeleteApiProjectsSourcesRemoveResponseSchema,
    })
  },

  async listChats(projectId: string): Promise<ProjectChatItem[]> {
    const data = await httpClient(path(projectId, '/chats'), {
      schema: GetApiProjectsChatsListResponseSchema,
    })
    return data.chats
  },

  async createChat(projectId: string, title?: string): Promise<ProjectChatItem> {
    const data = await httpClient(path(projectId, '/chats'), {
      method: 'POST',
      body: JSON.stringify(title ? { title } : {}),
      schema: PostApiProjectsChatsCreateResponseSchema,
    })
    return data.chat
  },

  async joinChat(projectId: string, chatId: number): Promise<void> {
    await httpClient(path(projectId, `/chats/${chatId}`), {
      method: 'PUT',
      schema: PutApiProjectsChatsJoinResponseSchema,
    })
  },

  async leaveChat(projectId: string, chatId: number): Promise<void> {
    await httpClient(path(projectId, `/chats/${chatId}`), {
      method: 'DELETE',
      schema: DeleteApiProjectsChatsLeaveResponseSchema,
    })
  },

  /** Who is in the project, its owner first. */
  async members(projectId: string): Promise<ProjectMemberItem[]> {
    const data = await httpClient(path(projectId, '/members'), {
      schema: GetApiProjectsSharingMembersResponseSchema,
    })
    return data.members
  },

  /** Leaves somebody else's project. Refused with 409 for a person a group brings in. */
  async leave(projectId: string): Promise<void> {
    await httpClient(path(projectId, '/members/me'), {
      method: 'DELETE',
      schema: DeleteApiProjectsSharingLeaveResponseSchema,
    })
  },

  /** Shares every chat the person has in the project with everybody in it. Answers how many. */
  async shareMyChats(projectId: string): Promise<number> {
    const data = await httpClient(path(projectId, '/chats/share'), {
      method: 'POST',
      schema: PostApiProjectsSharingChatsResponseSchema,
    })
    return data.shared
  },

  /** Shares one of the person's own chats with everybody in the project, or takes it back. */
  async setChatShared(
    projectId: string,
    chatId: number,
    sharedWithProject: boolean
  ): Promise<ProjectChatItem> {
    const data = await httpClient(path(projectId, `/chats/${chatId}`), {
      method: 'PATCH',
      body: JSON.stringify({ sharedWithProject }),
      schema: PatchApiProjectsSharingChatResponseSchema,
    })
    return data.chat
  },

  /** Shows a file only the person sees to everybody in the project, with the attachments of a mail. */
  async showSource(projectId: string, fileId: number): Promise<ProjectSourceItem> {
    const data = await httpClient(path(projectId, `/sources/${fileId}/share`), {
      method: 'POST',
      schema: PostApiProjectsSharingSourceResponseSchema,
    })
    return data.source
  },
}
