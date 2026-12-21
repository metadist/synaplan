import type { RouteLocationRaw } from 'vue-router'

export type ProjectTabId = 'chats' | 'files' | 'ai'

/** The tabs of the page in two panes; `chat` exists only where it is one column. */
export type WorkspaceTabId = 'chat' | 'tasks' | 'calendar' | 'files' | 'ai'

const TABS: readonly ProjectTabId[] = ['chats', 'files', 'ai']
const WORKSPACE_TABS: readonly WorkspaceTabId[] = ['tasks', 'calendar', 'files', 'ai']

/** The project page, opened on its Files tab. */
export function projectFilesLink(projectId: string): RouteLocationRaw {
  return { name: 'project', params: { id: projectId }, query: { tab: 'files' } }
}

/**
 * The tab a project page opens on: the one its link asked for, else Chats.
 * A project without a chat opens on Files: that is where a new one is filled.
 */
export function openingProjectTab(asked: unknown, chatCount: number): ProjectTabId {
  const wished = TABS.find((tab) => tab === asked)
  if (wished) return wished
  return chatCount === 0 ? 'files' : 'chats'
}

/**
 * The tab the page in two panes opens on: the one its link asked for, else
 * Files beside the chat, and the chat where the page is one column.
 */
export function openingWorkspaceTab(asked: unknown, twoPanes: boolean): WorkspaceTabId {
  const wished = WORKSPACE_TABS.find((tab) => tab === asked)
  if (wished) return wished
  return twoPanes ? 'files' : 'chat'
}
